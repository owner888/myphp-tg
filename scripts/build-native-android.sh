#!/usr/bin/env bash
set -euo pipefail

SCRIPTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
TARGET="${1:-all}"

case "${TARGET}" in
    singbox)
        "${SCRIPTS_DIR}/build-singbox-android.sh"
        ;;
    tdlib)
        "${SCRIPTS_DIR}/build-tdlib-android.sh"
        ;;
    all)
        "${SCRIPTS_DIR}/build-singbox-android.sh"
        "${SCRIPTS_DIR}/build-tdlib-android.sh"
        ;;
    *)
        echo "Usage: $0 [all|singbox|tdlib]" >&2
        exit 1
        ;;
esac