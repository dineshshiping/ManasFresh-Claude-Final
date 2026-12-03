/// Null-safe JSON readers. Missing or mistyped fields fall back to safe defaults.
class J {
  J._();

  static Map<String, dynamic> map(dynamic v) => v is Map<String, dynamic>
      ? v
      : (v is Map
            ? v.map((k, val) => MapEntry('$k', val))
            : <String, dynamic>{});

  static List<dynamic> list(dynamic v) => v is List ? v : const [];

  static String str(Map<String, dynamic> m, String k, [String fallback = '']) {
    final v = m[k];
    if (v == null) return fallback;
    return v is String ? v : '$v';
  }

  static String? strOrNull(Map<String, dynamic> m, String k) {
    final v = m[k];
    if (v == null) return null;
    final s = v is String ? v : '$v';
    return s.isEmpty ? null : s;
  }

  static int integer(Map<String, dynamic> m, String k, [int fallback = 0]) {
    final v = m[k];
    if (v is int) return v;
    if (v is num) return v.toInt();
    if (v is String) return int.tryParse(v) ?? fallback;
    return fallback;
  }

  static bool boolean(
    Map<String, dynamic> m,
    String k, [
    bool fallback = false,
  ]) {
    final v = m[k];
    if (v is bool) return v;
    if (v is num) return v != 0;
    if (v is String) return v == '1' || v == 'true';
    return fallback;
  }

  /// Money values are decimal strings ("123.45"); keep them as strings to avoid float drift.
  static String money(Map<String, dynamic> m, String k) {
    final v = m[k];
    if (v is String && RegExp(r'^-?\d+(\.\d{1,2})?$').hasMatch(v)) return v;
    if (v is num) return v.toStringAsFixed(2);
    return '0.00';
  }

  static DateTime? date(Map<String, dynamic> m, String k) {
    final v = m[k];
    return v is String ? DateTime.tryParse(v)?.toLocal() : null;
  }
}
