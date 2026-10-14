#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
NATIVE="$ROOT/native"
APK_SRC="$NATIVE/android/app/build/outputs/apk/debug/app-debug.apk"
DEST_DIR="$ROOT/public/downloads"
GRADLE="$NATIVE/android/app/build.gradle"

export ANDROID_HOME="${ANDROID_HOME:-/opt/android-sdk}"
export PATH="$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$PATH"
if [ -z "${JAVA_HOME:-}" ]; then
    JAVA_BIN="$(command -v java)"
    export JAVA_HOME="$(dirname "$(dirname "$(readlink -f "$JAVA_BIN")")")"
fi

VERSION="$(sed -n 's/.*versionName "\([^"]*\)".*/\1/p' "$GRADLE" | head -1)"
CODE="$(sed -n 's/.*versionCode \([0-9]*\).*/\1/p' "$GRADLE" | head -1)"

cd "$NATIVE"
npx cap sync android
cd android
./gradlew assembleDebug

mkdir -p "$DEST_DIR"
cp -f "$APK_SRC" "$DEST_DIR/richbot-android.apk"
DEST_DIR="$DEST_DIR" VERSION="$VERSION" CODE="$CODE" python3 - <<'PY'
import json, os, datetime
dest = os.environ["DEST_DIR"]
meta = {
    "version": os.environ["VERSION"],
    "versionCode": int(os.environ["CODE"]),
    "built_at": datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0).isoformat(),
    "filename": "richbot-android.apk",
}
os.makedirs(dest, exist_ok=True)
with open(os.path.join(dest, "android.json"), "w") as f:
    json.dump(meta, f, indent=2)
    f.write("\n")
print("Published", meta)
PY
