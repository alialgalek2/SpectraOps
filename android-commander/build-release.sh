#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"

BUILD_TYPE="${1:-Release}"
if [ -x "./gradlew" ]; then
  GRADLE_CMD="./gradlew"
elif command -v gradle >/dev/null 2>&1; then
  GRADLE_CMD="gradle"
else
  echo "[ERROR] ./gradlew or gradle not found. Open android-commander/ in Android Studio or install Gradle." >&2
  exit 1
fi

if [ -z "${ANDROID_HOME:-}" ] && [ -z "${ANDROID_SDK_ROOT:-}" ]; then
  echo "[ERROR] ANDROID_HOME / ANDROID_SDK_ROOT is not set. Install Android SDK (API 35)." >&2
  exit 1
fi

TASK="assembleRelease"
if [ "$BUILD_TYPE" = "Debug" ]; then TASK="assembleDebug"; fi
"$GRADLE_CMD" "$TASK"

mkdir -p ../storage/releases
DEST="../storage/releases/SpectraOps-Commander.apk"
for CAND in app/build/outputs/apk/release/app-release.apk app/build/outputs/apk/release/app-release-unsigned.apk app/build/outputs/apk/debug/app-debug.apk; do
  if [ -f "$CAND" ]; then
    cp -f "$CAND" "$DEST"
    echo "[OK] Published $DEST"
    sha256sum "$DEST" || shasum -a 256 "$DEST"
    exit 0
  fi
done

echo "[ERROR] APK output not found." >&2
exit 1
