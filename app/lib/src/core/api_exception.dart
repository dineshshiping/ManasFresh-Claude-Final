/// Normalized error for every API failure (HTTP envelope errors, timeouts, network problems).
class ApiException implements Exception {
  ApiException({
    required this.status,
    required this.code,
    required this.message,
    this.fieldErrors = const {},
  });

  factory ApiException.network() => ApiException(
    status: 0,
    code: 'NETWORK_ERROR',
    message: 'No connection. Check your internet and try again.',
  );

  factory ApiException.timeout() => ApiException(
    status: 0,
    code: 'TIMEOUT',
    message: 'The server took too long to respond. Please try again.',
  );

  factory ApiException.badResponse(int status) => ApiException(
    status: status,
    code: 'BAD_RESPONSE',
    message: 'Unexpected response from the server.',
  );

  final int status;
  final String code;
  final String message;
  final Map<String, String> fieldErrors;

  bool get isUnauthorized => status == 401;
  bool get isMaintenance => code == 'MAINTENANCE_MODE';
  bool get isNetwork => status == 0;

  /// Message for a field, falling back to null.
  String? field(String name) => fieldErrors[name];

  @override
  String toString() => 'ApiException($status, $code): $message';
}
