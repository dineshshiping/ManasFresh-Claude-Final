import 'dart:async';
import 'dart:io';

import 'package:firebase_auth/firebase_auth.dart' as fb;
import 'package:firebase_core/firebase_core.dart';
import 'package:flutter/foundation.dart';

import '../config/app_config.dart';
import '../core/api_exception.dart';
import '../core/manasfresh_api.dart';
import '../core/token_store.dart';
import '../models/json.dart';
import '../models/models.dart';

/// Sign-in state. Tokens live only in secure storage and are removed on logout/expiry.
class AuthProvider extends ChangeNotifier {
  AuthProvider(this.api, this.tokens) {
    api.client.onUnauthorized = (_) => _expire();
  }

  final ManasFreshApi api;
  final TokenStore tokens;

  AppUser? user;
  bool initialized = false;
  String? _challengeId;
  String? _phone;
  String? _firebaseVerificationId;

  bool get isSignedIn => user != null;
  String? get pendingPhone => _phone;

  String get _device => 'ManasFresh ${Platform.operatingSystem}';

  Future<void> bootstrap() async {
    final token = await tokens.read();
    if (token != null && token.isNotEmpty) {
      try {
        user = await api.verifyToken();
      } on ApiException catch (e) {
        if (e.isUnauthorized) await tokens.clear();
      }
    }
    initialized = true;
    notifyListeners();
  }

  static String? normalizePhone(String raw) {
    final cleaned = raw.replaceAll(RegExp(r'[\s\-()]'), '');
    if (RegExp(r'^\+[1-9]\d{7,14}$').hasMatch(cleaned)) return cleaned;
    final digits = cleaned.replaceAll(RegExp(r'\D'), '');
    if (RegExp(r'^[6-9]\d{9}$').hasMatch(digits)) return '+91$digits';
    if (RegExp(r'^0[6-9]\d{9}$').hasMatch(digits)) {
      return '+91${digits.substring(1)}';
    }
    if (RegExp(r'^91[6-9]\d{9}$').hasMatch(digits)) return '+$digits';
    return null;
  }

  /// Sends an OTP through the backend (sms_webhook/dummy) or Firebase (firebase mode).
  Future<int> sendOtp(String phone, {required String otpMode}) async {
    _phone = phone;
    if (otpMode == 'firebase') {
      await _ensureFirebase();
      final completer = Completer<void>();
      await fb.FirebaseAuth.instance.verifyPhoneNumber(
        phoneNumber: phone,
        timeout: const Duration(seconds: 60),
        verificationCompleted: (credential) async {
          // Android auto-retrieval: sign in immediately.
          try {
            await _exchangeFirebase(
              await fb.FirebaseAuth.instance.signInWithCredential(credential),
            );
          } catch (_) {}
        },
        verificationFailed: (e) {
          if (!completer.isCompleted) {
            completer.completeError(
              ApiException(
                status: 0,
                code: 'FIREBASE_ERROR',
                message: e.message ?? 'Phone verification failed.',
              ),
            );
          }
        },
        codeSent: (verificationId, _) {
          _firebaseVerificationId = verificationId;
          if (!completer.isCompleted) completer.complete();
        },
        codeAutoRetrievalTimeout: (verificationId) =>
            _firebaseVerificationId = verificationId,
      );
      await completer.future;
      return 60;
    }
    final r = await api.requestOtp(phone);
    _challengeId = J.str(r, 'challenge_id');
    return J.integer(r, 'resend_after_seconds', 60);
  }

  Future<void> verifyOtp(String otp, {required String otpMode}) async {
    if (otpMode == 'firebase') {
      final id = _firebaseVerificationId;
      if (id == null) {
        throw ApiException(
          status: 0,
          code: 'OTP_INVALID',
          message: 'Request a new code first.',
        );
      }
      final cred = fb.PhoneAuthProvider.credential(
        verificationId: id,
        smsCode: otp,
      );
      await _exchangeFirebase(
        await fb.FirebaseAuth.instance.signInWithCredential(cred),
      );
      return;
    }
    final challenge = _challengeId;
    final phone = _phone;
    if (challenge == null || phone == null) {
      throw ApiException(
        status: 0,
        code: 'OTP_INVALID',
        message: 'Request a new code first.',
      );
    }
    await _storeSession(await api.verifyOtp(challenge, phone, otp, _device));
  }

  Future<void> _exchangeFirebase(fb.UserCredential cred) async {
    final idToken = await cred.user?.getIdToken();
    if (idToken == null) {
      throw ApiException(
        status: 0,
        code: 'FIREBASE_ERROR',
        message: 'Could not verify your phone.',
      );
    }
    await _storeSession(await api.firebaseExchange(idToken, _device));
    await fb.FirebaseAuth.instance.signOut();
  }

  Future<void> _ensureFirebase() async {
    if (Firebase.apps.isNotEmpty) return;
    if (!AppConfig.hasFirebaseOptions) {
      throw ApiException(
        status: 0,
        code: 'FIREBASE_NOT_CONFIGURED',
        message: 'Phone sign-in is not configured in this app build.',
      );
    }
    await Firebase.initializeApp(
      options: const FirebaseOptions(
        apiKey: AppConfig.firebaseApiKey,
        appId: AppConfig.firebaseAppId,
        messagingSenderId: AppConfig.firebaseSenderId,
        projectId: AppConfig.firebaseProjectId,
      ),
    );
  }

  Future<void> _storeSession(Map<String, dynamic> data) async {
    final token = J.str(data, 'access_token');
    if (token.isEmpty) throw ApiException.badResponse(200);
    await tokens.write(token);
    user = AppUser.fromJson(J.map(data['user']));
    _challengeId = null;
    notifyListeners();
  }

  Future<void> refreshUser() async {
    user = await api.profile();
    notifyListeners();
  }

  void setUser(AppUser u) {
    user = u;
    notifyListeners();
  }

  /// Change phone: the server revokes every token and returns a new one.
  Future<void> changePhone(String challengeId, String phone, String otp) async {
    await _storeSession(await api.changePhone(challengeId, phone, otp));
  }

  Future<void> logout() async {
    try {
      await api.logout();
    } on ApiException {
      // token may already be invalid; local sign-out still proceeds
    }
    await _expire();
  }

  Future<void> logoutAll(String challengeId, String otp) async {
    await api.logoutAll(challengeId, otp);
    await _expire();
  }

  Future<void> _expire() async {
    await tokens.clear();
    if (user != null) {
      user = null;
      notifyListeners();
    }
  }
}
