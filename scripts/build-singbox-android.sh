#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC_DIR="${ROOT_DIR}/native/singbox"
OUT_DIR="${ROOT_DIR}/android/jniLibs/arm64-v8a"
OUT_SO="${OUT_DIR}/libsingbox.so"
API_LEVEL="${ANDROID_API_LEVEL:-24}"
TAGS="${SINGBOX_TAGS:-with_quic,with_utls,with_clash_api}"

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

NDK_DIR="$(find_ndk)"
case "$(uname -s)-$(uname -m)" in
    Darwin-arm64|Darwin-x86_64) HOST_TAG="darwin-x86_64" ;;
    Linux-x86_64)               HOST_TAG="linux-x86_64" ;;
    Linux-aarch64)              HOST_TAG="linux-aarch64" ;;
    *) echo "Error: Unsupported host $(uname -s)-$(uname -m)" >&2; exit 1 ;;
esac

TOOLCHAIN="${NDK_DIR}/toolchains/llvm/prebuilt/${HOST_TAG}"
CC="${TOOLCHAIN}/bin/aarch64-linux-android${API_LEVEL}-clang"
STRIP="${TOOLCHAIN}/bin/llvm-strip"
READELF="${TOOLCHAIN}/bin/llvm-readelf"

if [ ! -x "${CC}" ]; then
    echo "Error: NDK clang not found at ${CC}" >&2
    exit 1
fi

mkdir -p "${OUT_DIR}"

echo "==> Building libsingbox.so (android/arm64-v8a, API ${API_LEVEL}, tags: ${TAGS})"
echo "    NDK: ${NDK_DIR}"

cd "${SRC_DIR}"
go mod tidy

CGO_ENABLED=1 \
GOOS=android \
GOARCH=arm64 \
CC="${CC}" \
CGO_LDFLAGS="-Wl,-z,max-page-size=16384 -Wl,-z,common-page-size=16384 -Wl,-soname,libsingbox.so" \
go build \
    -buildmode=c-shared \
    -tags "${TAGS}" \
    -trimpath \
    -ldflags="-s -w -buildid= -X github.com/sagernet/sing-box/constant.Version=1.14.6" \
    -o "${OUT_SO}" \
    .

# Go generates a companion .h file next to .so; keep it in native/singbox/ instead of jniLibs/
if [ -f "${OUT_DIR}/libsingbox.h" ]; then
    mv "${OUT_DIR}/libsingbox.h" "${SRC_DIR}/libsingbox.h"
fi

if [ -x "${STRIP}" ]; then
    "${STRIP}" --strip-unneeded "${OUT_SO}" || true
fi

echo "==> Built: ${OUT_SO}"
ls -lh "${OUT_SO}"

if [ -x "${READELF}" ]; then
    echo "==> Verifying 16KB ELF LOAD alignment:"
    "${READELF}" -l "${OUT_SO}" | grep -E "LOAD|Align" | head -n 6 || true
fi