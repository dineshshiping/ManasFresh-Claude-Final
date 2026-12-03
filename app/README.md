# ManasFresh mobile app

Flutter app (Provider) for the ManasFresh store. It uses the same JSON API as the website.

## Toolchain (pinned)

* Flutter **3.50.1** stable, Dart **3.14.0**; `pubspec.lock` is committed — use `flutter pub get --enforce-lockfile`
* Android: `com.manasfresh.app`, minSdk 24, target/compile SDK 36, AGP 9.3.1, Kotlin 2.4.20, Gradle 9.5.0 (wrapper committed), JDK 17
* iOS: `com.manasfresh.app`, deployment target 15.0

## Structure

```
lib/main.dart                  validates build config, starts the app
lib/src/config/app_config.dart --dart-define values and the https rule
lib/src/core/                  ApiClient (envelope, timeout, safe retries), ApiException, TokenStore (secure storage), ManasFreshApi
lib/src/models/                null-safe models; money stays as decimal strings
lib/src/providers/             Auth, Settings, Catalog, Cart, Address, Orders, Wallet, Content
lib/src/screens/               home/catalog, cart/checkout, orders/proof, account (login, profile, addresses, wallet, blog, about)
lib/src/widgets/common.dart    loading/empty/error views, INR formatting, confirmation dialog
```

## Run and build

```bash
flutter pub get --enforce-lockfile
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8080 --dart-define=APP_ENV=development
dart format --output=none --set-exit-if-changed lib test
flutter analyze
flutter test
flutter build apk --debug --dart-define=API_BASE_URL=http://10.0.2.2:8080 --dart-define=APP_ENV=development
flutter build apk --release --dart-define=API_BASE_URL=https://your-domain --dart-define=APP_ENV=production
flutter build ios --no-codesign --dart-define=API_BASE_URL=https://your-domain --dart-define=APP_ENV=staging
```

`http` is accepted only for debug builds with `APP_ENV=development` pointing at `localhost`, `127.0.0.1`, `10.0.2.2` or `10.0.3.2`. Android cleartext is allowed only by `android/app/src/debug/res/xml/network_security_config_debug.xml`; the main manifest sets `usesCleartextTraffic="false"`.

Release signing uses `android/key.properties` (ignored by git). Without it the release build is debug-signed for QA and must not be published.

Firebase phone sign-in: see `../FIREBASE.md`. Icons are generated from the original leaf logo by `php ../bin/generate-app-icons.php`.
