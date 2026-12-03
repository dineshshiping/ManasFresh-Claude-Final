# Firebase phone OTP

ManasFresh can verify phone numbers with Firebase Authentication. The client (web page or app) completes Firebase phone sign-in, then sends the Firebase **ID token** to `api/auth/firebase-exchange.php`. The server verifies it and issues its own session (web) or Bearer token (app). The phone number is taken only from the token's verified `phone_number` claim.

## Server verification

`includes/Services/FirebaseVerifier.php` uses the pinned Composer package `firebase/php-jwt` **7.2.2** and checks:

* RS256 signature against Google's certificates (`securetoken@system.gserviceaccount.com`), cached in `storage/cache/firebase-certs.json` for the `Cache-Control: max-age` period (60 s–24 h), refreshed when an unknown `kid` appears
* `iss = https://securetoken.google.com/<project-id>`, `aud = <project-id>`
* `exp`, `iat`, and `auth_time` (sign-in at most one hour old), 60 s leeway
* non-empty `sub` and an E.164 `phone_number`

The server needs outbound HTTPS to `www.googleapis.com`.

## Shared hosting and Composer

Firebase mode needs `vendor/`. If the host has no Composer, run `composer install --no-dev --optimize-autoloader` locally with PHP 8.1+ and upload `vendor/` (it is protected by `.htaccess`). The installer refuses Firebase mode when the dependency is missing.

## Firebase console

1. Create a project and enable **Authentication → Sign-in method → Phone**.
2. **Authorized domains:** add your store domain (needed for the web reCAPTCHA flow).
3. Register a **Web app** and note `apiKey`, `authDomain`, `projectId`, `appId`. These web client identifiers are public by design.
4. Admin → Settings → OTP (or installer step 5): OTP provider *Firebase*, project ID, auth domain, web API key and web app ID. The optional *Firebase server API key* setting is a password field and is never exposed.

Phone sign-in on the web loads the Firebase JS SDK from `www.gstatic.com` only on the login and change-phone pages; the Content-Security-Policy is widened for those pages only.

## Android app

1. In Firebase add an **Android app** with package `com.manasfresh.app`.
2. Add the **SHA-1 and SHA-256** fingerprints of your debug and release/upload keys (`keytool -list -v -keystore …`). Phone auth on Android needs them (Play Integrity / reCAPTCHA fallback).
3. The app is configured with `--dart-define` instead of `google-services.json`, so no Firebase config file is committed:

```bash
flutter build apk --release \
  --dart-define=API_BASE_URL=https://your-domain --dart-define=APP_ENV=production \
  --dart-define=FIREBASE_API_KEY=<android api key> --dart-define=FIREBASE_APP_ID=<1:…:android:…> \
  --dart-define=FIREBASE_PROJECT_ID=<project-id> --dart-define=FIREBASE_SENDER_ID=<project number>
```

If you prefer `google-services.json`, keep it out of source control (it is rejected by `tests/tools/security-scan.sh`) and add it in CI from a secret.

## iOS app

1. Add an **iOS app** with bundle ID `com.manasfresh.app` and use its `appId` for `FIREBASE_APP_ID`.
2. Upload an **APNs authentication key** (Project settings → Cloud Messaging) so Firebase can use silent push for verification.
3. In Xcode (Runner → Info → URL Types) add the **encoded app ID** URL scheme shown in the Firebase console (`app-1-…-ios-…`) for the reCAPTCHA fallback.
4. Enable the *Push Notifications* capability and *Background Modes → Remote notifications* for the release signing team.

## Testing

Firebase allows fictional test numbers (Authentication → Sign-in method → Phone → Phone numbers for testing). For automated tests the backend suite signs its own RS256 tokens and seeds the certificate cache (`tests/Integration/AuthAndWalletTest::testFirebaseTokenVerification`), covering valid tokens and wrong audience, issuer, expiry, missing phone, empty subject, stale `auth_time` and tampered signatures.
