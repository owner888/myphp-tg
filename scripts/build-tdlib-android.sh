#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CACHE_DIR="${ROOT_DIR}/native/.cache"
OUT_DIR="${ROOT_DIR}/android/jniLibs/arm64-v8a"
OUT_SO="${OUT_DIR}/libtdjson.so"

API_LEVEL="${ANDROID_API_LEVEL:-24}"
OPENSSL_VER="${OPENSSL_VERSION:-3.3.2}"
TDLIB_REF="${TDLIB_REF:-master}"
JOBS="${BUILD_JOBS:-$(sysctl -n hw.ncpu 2>/dev/null || nproc 2>/dev/null || echo 4)}"

find_ndk() {
    if [ -n "${ANDROID_NDK_HOME:-}" ] && [ -d "${ANDROID_NDK_HOME}" ]; then
        echo "${ANDROID_NDK_HOME}"
        return
    fi
    local candidates=(
        "${HOME}/Library/Android/sdk/ndk"
        "${ANDROID_SDK_ROOT:-/nonexistent}/ndk"
        "${ANDROID_HOME:-/nonexistent}/ndk"
        "/usr/local/lib/android/sdk/ndk"
    )
    for base in "${candidates[@]}"; do
        if [ -d "${base}" ]; then
            local latest
            latest="$(ls -1 "${base}" | sort -V | tail -n 1)"
            if [ -n "${latest}" ] && [ -d "${base}/${latest}" ]; then
                echo "${base}/${latest}"
                return
            fi
        fi
    done
    echo "Error: Android NDK not found. Set ANDROID_NDK_HOME." >&2
    exit 1
}

for cmd in git cmake gperf curl tar; do
    command -v "${cmd}" >/dev/null 2>&1 || { echo "Error: missing required tool '${cmd}'" >&2; exit 1; }
done

NDK_DIR="$(find_ndk)"
case "$(uname -s)-$(uname -m)" in
    Darwin-arm64|Darwin-x86_64) HOST_TAG="darwin-x86_64" ;;
    Linux-x86_64)               HOST_TAG="linux-x86_64" ;;
    Linux-aarch64)              HOST_TAG="linux-aarch64" ;;
    *) echo "Error: Unsupported host $(uname -s)-$(uname -m)" >&2; exit 1 ;;
esac

TOOLCHAIN="${NDK_DIR}/toolchains/llvm/prebuilt/${HOST_TAG}"
STRIP="${TOOLCHAIN}/bin/llvm-strip"
READELF="${TOOLCHAIN}/bin/llvm-readelf"

mkdir -p "${CACHE_DIR}" "${OUT_DIR}"

# ------------------------------------------------------------------------------
# 1. Build static OpenSSL for android-arm64 (cached)
# ------------------------------------------------------------------------------
OPENSSL_PREFIX="${CACHE_DIR}/openssl-${OPENSSL_VER}-android-arm64"
if [ ! -f "${OPENSSL_PREFIX}/lib/libcrypto.a" ] || [ ! -f "${OPENSSL_PREFIX}/lib/libssl.a" ]; then
    echo "==> Building OpenSSL ${OPENSSL_VER} (static, android-arm64)..."
    OPENSSL_TAR="${CACHE_DIR}/openssl-${OPENSSL_VER}.tar.gz"
    OPENSSL_SRC="${CACHE_DIR}/openssl-${OPENSSL_VER}"
    if [ ! -f "${OPENSSL_TAR}" ]; then
        curl -fL "https://www.openssl.org/source/openssl-${OPENSSL_VER}.tar.gz" -o "${OPENSSL_TAR}"
    fi
    rm -rf "${OPENSSL_SRC}"
    tar -xzf "${OPENSSL_TAR}" -C "${CACHE_DIR}"

    (
        cd "${OPENSSL_SRC}"
        export ANDROID_NDK_ROOT="${NDK_DIR}"
        export PATH="${TOOLCHAIN}/bin:${PATH}"
        ./Configure android-arm64 \
            -D__ANDROID_API__="${API_LEVEL}" \
            no-shared no-tests no-ui-console \
            --prefix="${OPENSSL_PREFIX}" \
            --openssldir="${OPENSSL_PREFIX}/ssl"
        make -j"${JOBS}" build_libs
        make install_dev
    )
else
    echo "==> Using cached OpenSSL at ${OPENSSL_PREFIX}"
fi

# ------------------------------------------------------------------------------
# 2. Fetch TDLib source (cached)
# ------------------------------------------------------------------------------
TD_SRC="${CACHE_DIR}/td"
if [ ! -d "${TD_SRC}/.git" ]; then
    echo "==> Cloning TDLib (${TDLIB_REF})..."
    git clone --depth 1 --branch "${TDLIB_REF}" https://github.com/tdlib/td.git "${TD_SRC}"
else
    echo "==> Using cached TDLib source at ${TD_SRC}"
fi

# ------------------------------------------------------------------------------
# 3. Host prepare_cross_compiling step (generates TL schemas & C++ sources)
# ------------------------------------------------------------------------------
TD_NATIVE_BUILD="${CACHE_DIR}/td-build-native"
if [ ! -f "${TD_NATIVE_BUILD}/.prepared" ]; then
    echo "==> Running TDLib host prepare_cross_compiling..."
    mkdir -p "${TD_NATIVE_BUILD}"
    cmake -S "${TD_SRC}" -B "${TD_NATIVE_BUILD}" \
        -DCMAKE_BUILD_TYPE=Release
    cmake --build "${TD_NATIVE_BUILD}" --target prepare_cross_compiling -j"${JOBS}"
    touch "${TD_NATIVE_BUILD}/.prepared"
else
    echo "==> Using cached TDLib host codegen"
fi

# ------------------------------------------------------------------------------
# 4. Cross-compile libtdjson.so for Android arm64-v8a (16KB page aligned)
# ------------------------------------------------------------------------------
TD_ANDROID_BUILD="${CACHE_DIR}/td-build-android-arm64"
echo "==> Cross-compiling libtdjson.so (android/arm64-v8a, API ${API_LEVEL}, 16KB aligned)..."
mkdir -p "${TD_ANDROID_BUILD}"

cmake -S "${TD_SRC}" -B "${TD_ANDROID_BUILD}" \
    -DCMAKE_TOOLCHAIN_FILE="${NDK_DIR}/build/cmake/android.toolchain.cmake" \
    -DANDROID_ABI=arm64-v8a \
    -DANDROID_PLATFORM="android-${API_LEVEL}" \
    -DANDROID_STL=c++_static \
    -DCMAKE_BUILD_TYPE=MinSizeRel \
    -DOPENSSL_ROOT_DIR="${OPENSSL_PREFIX}" \
    -DOPENSSL_INCLUDE_DIR="${OPENSSL_PREFIX}/include" \
    -DOPENSSL_CRYPTO_LIBRARY="${OPENSSL_PREFIX}/lib/libcrypto.a" \
    -DOPENSSL_SSL_LIBRARY="${OPENSSL_PREFIX}/lib/libssl.a" \
    -DTD_ENABLE_LTO=OFF \
    -DCMAKE_C_FLAGS="-Os -ffunction-sections -fdata-sections" \
    -DCMAKE_CXX_FLAGS="-Os -ffunction-sections -fdata-sections -fvisibility=hidden" \
    -DCMAKE_SHARED_LINKER_FLAGS="-Wl,-z,max-page-size=16384 -Wl,-z,common-page-size=16384 -Wl,--gc-sections -Wl,--exclude-libs,ALL"

cmake --build "${TD_ANDROID_BUILD}" --target tdjson -j"${JOBS}"

BUILT_SO="$(find "${TD_ANDROID_BUILD}" -name 'libtdjson.so' | head -n 1)"
if [ -z "${BUILT_SO}" ] || [ ! -f "${BUILT_SO}" ]; then
    echo "Error: libtdjson.so was not produced" >&2
    exit 1
fi

cp "${BUILT_SO}" "${OUT_SO}"
if [ -x "${STRIP}" ]; then
    "${STRIP}" --strip-all "${OUT_SO}" || true
fi

echo "==> Built: ${OUT_SO}"
ls -lh "${OUT_SO}"

if [ -x "${READELF}" ]; then
    echo "==> Verifying 16KB ELF LOAD alignment:"
    "${READELF}" -l "${OUT_SO}" | grep -E "LOAD|Align" | head -n 6 || true
fi