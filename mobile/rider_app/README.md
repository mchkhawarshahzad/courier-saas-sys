# Courier Rider

The app for riders, for Android and iOS. One app serves all courier companies: a rider scans or types the address of the company once and signs in with the same account as on the web page `/rider`.

It works without a connection. What a rider does is stored on the phone first and shown at once, then sent in order. The server records every action once, with the time it happened. How this works is described in [docs/MODULES.md](../../docs/MODULES.md), "Rider app and offline sync".

## Where things are

| Folder | What it holds |
|---|---|
| `lib/src/core` | `api.dart` (requests), `store.dart` (SQLite: work, queue, files, positions), `sync.dart` (sending in order), `picture.dart` (the work with unsent actions on top), `device.dart` (keystore, location, push), `app_state.dart` |
| `lib/src/ui` | The screens |
| `lib/src/l10n/texts.dart` | Arabic and Urdu; the English text is the key |
| `test` | Money, queue, texts, and every screen in several languages, sizes and colours |
| `test/server` | The phone in `tests/Mobile/RiderAppSyncTest.php`, which runs this code against the real server |

## Working on it

Flutter 3.50 is needed.

```bash
flutter pub get
```

```bash
flutter run
```

A debug build also accepts a server without a certificate on `*.localhost` or `10.0.2.2`. A release accepts only HTTPS.

```bash
flutter analyze && flutter test
```

The test against the server is started from the main folder of the project. It needs PHP, MySQL and the test database (see [docs/INSTALLATION.md](../../docs/INSTALLATION.md)):

```bash
composer test:mobile
```

## Push messages

Without them the app looks for new work every minute while it is open, and says so in its settings. To switch them on you need a Firebase project:

1. Add an Android app `com.couriersaas.rider_app` and an iOS app `com.couriersaas.riderApp` to the project. For iOS, upload the APNs key of your Apple account there.
2. Give the values of the project to the build, once for each platform, because `FIREBASE_APP_ID` and `FIREBASE_API_KEY` differ:

   ```bash
   flutter build appbundle --dart-define=FIREBASE_PROJECT_ID=... --dart-define=FIREBASE_SENDER_ID=... --dart-define=FIREBASE_APP_ID=... --dart-define=FIREBASE_API_KEY=...
   ```

3. Set `FCM_CREDENTIALS` on the server (see [docs/DEPLOYMENT.md](../../docs/DEPLOYMENT.md)).

Messages say only that the work has changed. Names and addresses never pass through Firebase.

## Releasing

Raise `version` in `pubspec.yaml` first. `RIDER_APP_MIN_VERSION` on the server makes older versions ask for an update; what they have stored is kept.

**Android.** Make a keystore once and keep it safe: updates must be signed with the same one. Then write `android/key.properties`, which stays out of the repository:

```
storeFile=/safe/place/rider.jks
storePassword=...
keyAlias=rider
keyPassword=...
```

`flutter build appbundle` then makes the package for Google Play. Without the file it is signed with a debug key, which is enough to try the app on a phone. In the Play Console, declare the foreground service for location: "shows the branch where riders are during a shift they started themselves".

**iOS.** Needs a Mac with Xcode and an Apple developer account. Open `ios/Runner.xcworkspace`, choose your team under Signing, and run `flutter build ipa`.
