import 'package:flutter/foundation.dart';

/// Build-time configuration supplied with `--dart-define` (never hard-coded secrets).
///
///   flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8080 --dart-define=APP_ENV=development
///   flutter build apk --release --dart-define=API_BASE_URL=https://shop.example.com --dart-define=APP_ENV=production
///
/// Firebase phone auth (only when the store's otp_mode is "firebase"):
///   --dart-define=FIREBASE_API_KEY=... --dart-define=FIREBASE_APP_ID=...
///   --dart-define=FIREBASE_PROJECT_ID=... --dart-define=FIREBASE_SENDER_ID=...
class AppConfig {
  AppConfig._();

  static const String apiBaseUrl = String.fromEnvironment('API_BASE_URL');
  static const String environment = String.fromEnvironment(
    'APP_ENV',
    defaultValue: 'development',
  );
  static const String firebaseApiKey = String.fromEnvironment(
    'FIREBASE_API_KEY',
  );
  static const String firebaseAppId = String.fromEnvironment('FIREBASE_APP_ID');
  static const String firebaseProjectId = String.fromEnvironment(
    'FIREBASE_PROJECT_ID',
  );
  static const String firebaseSenderId = String.fromEnvironment(
    'FIREBASE_SENDER_ID',
  );

  static const Duration requestTimeout = Duration(seconds: 20);
  static const Duration uploadTimeout = Duration(seconds: 60);

  static bool get isProductionLike =>
      environment == 'production' || environment == 'staging';

  static bool get hasFirebaseOptions =>
      firebaseApiKey.isNotEmpty &&
      firebaseAppId.isNotEmpty &&
      firebaseProjectId.isNotEmpty &&
      firebaseSenderId.isNotEmpty;

  /// Returns a human readable configuration problem, or null when valid.
  /// HTTPS is mandatory for staging/production and for every release build;
  /// cleartext is accepted only in debug builds pointing at a local host.
  static String? validationError({String? baseUrl, String? env, bool? debug}) {
    final raw = baseUrl ?? apiBaseUrl;
    final e = env ?? environment;
    final isDebug = debug ?? kDebugMode;
    if (raw.isEmpty) {
      return 'API_BASE_URL is not set. Build with --dart-define=API_BASE_URL=https://your-store.example';
    }
    final uri = Uri.tryParse(raw);
    if (uri == null || !uri.hasScheme || uri.host.isEmpty) {
      return 'API_BASE_URL is not a valid absolute URL.';
    }
    if (!['production', 'staging', 'development'].contains(e)) {
      return 'APP_ENV must be production, staging or development.';
    }
    if (uri.scheme != 'https') {
      const localHosts = ['localhost', '127.0.0.1', '10.0.2.2', '10.0.3.2'];
      final local = localHosts.contains(uri.host);
      if (uri.scheme != 'http' || !isDebug || e != 'development' || !local) {
        return 'API_BASE_URL must use https (http is allowed only for local debug builds).';
      }
    }
    return null;
  }

  /// Base URL without trailing slash.
  static String get baseUrl => apiBaseUrl.replaceAll(RegExp(r'/+$'), '');
}
