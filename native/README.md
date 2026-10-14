# RichBot Android app

A Capacitor wrapper around the live chat at `https://richbot9000.com/app/mobile`.

That page is chat and call only: type, hold-to-talk, or Call. It does not include the admin nav.

## One-time setup

```bash
export ANDROID_HOME=/opt/android-sdk
export PATH="$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$PATH"

cd native
npm install
npx cap add android   # skip if android/ already exists
```

Add microphone permission if it is not already in `android/app/src/main/AndroidManifest.xml`:

```xml
<uses-permission android:name="android.permission.INTERNET" />
<uses-permission android:name="android.permission.RECORD_AUDIO" />
<uses-permission android:name="android.permission.MODIFY_AUDIO_SETTINGS" />
```

## Build a debug APK

```bash
export ANDROID_HOME=/opt/android-sdk
cd native
npx cap sync android
cd android && ./gradlew assembleDebug
```

The APK is `android/app/build/outputs/apk/debug/app-debug.apk`.

Publish it to the website download page (`https://richbot9000.com/download`):

```bash
chmod +x native/publish-apk.sh
./native/publish-apk.sh
```

That copies the APK to `public/downloads/richbot-android.apk` and writes `public/downloads/android.json` with the version.

Install on a device:

```bash
adb install -r app/build/outputs/apk/debug/app-debug.apk
```

The first Hold to talk or Call prompt asks for the microphone.

## Notes

- Login uses the same SPA token as the website (`localStorage`).
- Voice uses `wss://richbot9000.com:9502`. The phone must be able to reach that port.
- Changing `server.url` in `capacitor.config.json` requires another `npx cap sync android`.
