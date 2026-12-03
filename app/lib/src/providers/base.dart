import 'package:flutter/foundation.dart';

import '../core/api_exception.dart';

enum LoadStatus { idle, loading, ready, error }

/// Shared loading/error bookkeeping for providers.
mixin LoadState on ChangeNotifier {
  LoadStatus status = LoadStatus.idle;
  ApiException? error;

  bool get isLoading => status == LoadStatus.loading;

  Future<T?> guard<T>(
    Future<T> Function() task, {
    bool notifyStart = true,
  }) async {
    status = LoadStatus.loading;
    error = null;
    if (notifyStart) notifyListeners();
    try {
      final r = await task();
      status = LoadStatus.ready;
      return r;
    } on ApiException catch (e) {
      error = e;
      status = LoadStatus.error;
      return null;
    } finally {
      notifyListeners();
    }
  }
}
