import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

import 'package:manasfresh/src/app.dart';
import 'package:manasfresh/src/config/app_config.dart';
import 'package:manasfresh/src/core/api_client.dart';
import 'package:manasfresh/src/core/api_exception.dart';
import 'package:manasfresh/src/core/manasfresh_api.dart';
import 'package:manasfresh/src/core/token_store.dart';
import 'package:manasfresh/src/models/models.dart';
import 'package:manasfresh/src/providers/auth_provider.dart';
import 'package:manasfresh/src/widgets/common.dart';

http.Response env(
  Object? data, {
  int status = 200,
  bool success = true,
  String? code,
  Map<String, String>? errors,
}) => http.Response(
  jsonEncode({
    'success': success,
    'message': success ? 'OK' : 'Failed',
    'data': success ? data : null,
    'error_code': code,
    'errors': ?errors,
  }),
  status,
  headers: {'content-type': 'application/json; charset=utf-8'},
);

Map<String, dynamic> product(int id) => {
  'id': id,
  'sku': 'SKU$id',
  'name': 'Organic Honey $id',
  'slug': 'honey-$id',
  'price': '499.00',
  'sale_price': '449.00',
  'effective_price': '449.00',
  'gst_percent': '5.00',
  'in_stock': true,
  'low_stock': false,
  'stock_available': 10,
  'image_url': null,
  'images': <String>[],
  'category': {'id': 1, 'name': 'Organic', 'slug': 'organic'},
};

MockClient fakeServer({bool maintenance = false, List<http.Request>? log}) =>
    MockClient((req) async {
      log?.add(req);
      final path = req.url.path;
      if (path.endsWith('init/settings.php')) {
        return env({
          'site_name': 'ManasFresh',
          'maintenance_mode': maintenance,
          'otp_mode': 'dummy',
          'payment_methods': ['upi', 'cod'],
        });
      }
      if (maintenance) {
        return env(null, status: 503, success: false, code: 'MAINTENANCE_MODE');
      }
      if (path.endsWith('init/home.php')) {
        return env({
          'slides': [],
          'categories': [
            {'id': 1, 'name': 'Organic', 'slug': 'organic', 'product_count': 2},
          ],
          'featured_products': [product(1), product(2)],
        });
      }
      if (path.endsWith('catalog/products.php')) {
        return env({
          'items': [product(1)],
          'page': 1,
          'page_size': 20,
          'total': 1,
          'total_pages': 1,
        });
      }
      if (path.endsWith('auth/request-otp.php')) {
        return env({
          'challenge_id': 'a' * 64,
          'expires_at': '2026-12-02T10:00:00Z',
          'resend_after_seconds': 60,
        });
      }
      if (path.endsWith('auth/verify-otp.php')) {
        final body = jsonDecode(req.body) as Map<String, dynamic>;
        if (body['otp'] != '123456') {
          return env(null, status: 422, success: false, code: 'OTP_INVALID');
        }
        return env({
          'access_token': 'tok_${'x' * 40}',
          'token_type': 'Bearer',
          'user': {
            'id': 7,
            'phone': '+919876543210',
            'wallet_balance': '0.00',
            'profile_complete': false,
          },
        });
      }
      if (path.endsWith('cart/index.php')) {
        return req.headers['Authorization'] == null
            ? env(null, status: 401, success: false, code: 'UNAUTHENTICATED')
            : env({
                'items': [],
                'item_count': 0,
                'subtotal': '0.00',
                'all_available': true,
              });
      }
      return env(null, status: 404, success: false, code: 'NOT_FOUND');
    });

ManasFreshApi apiWith(MockClient c, TokenStore tokens) => ManasFreshApi(
  ApiClient(baseUrl: 'https://shop.test', tokens: tokens, httpClient: c),
);

void main() {
  group('AppConfig', () {
    test('requires https outside local debug', () {
      expect(
        AppConfig.validationError(baseUrl: '', env: 'production', debug: false),
        isNotNull,
      );
      expect(
        AppConfig.validationError(
          baseUrl: 'https://shop.example.com',
          env: 'production',
          debug: false,
        ),
        isNull,
      );
      expect(
        AppConfig.validationError(
          baseUrl: 'http://shop.example.com',
          env: 'production',
          debug: false,
        ),
        isNotNull,
      );
      expect(
        AppConfig.validationError(
          baseUrl: 'http://10.0.2.2:8080',
          env: 'development',
          debug: true,
        ),
        isNull,
      );
      expect(
        AppConfig.validationError(
          baseUrl: 'http://10.0.2.2:8080',
          env: 'development',
          debug: false,
        ),
        isNotNull,
      );
      expect(
        AppConfig.validationError(
          baseUrl: 'http://10.0.2.2:8080',
          env: 'staging',
          debug: true,
        ),
        isNotNull,
      );
    });
  });

  group('ApiClient', () {
    test('unwraps the envelope and normalizes errors', () async {
      final api = apiWith(fakeServer(), MemoryTokenStore());
      final s = await api.settings();
      expect(s.siteName, 'ManasFresh');
      expect(s.paymentMethods, ['upi', 'cod']);
      await expectLater(
        api.cart(),
        throwsA(isA<ApiException>().having((e) => e.status, 'status', 401)),
      );
    });

    test('sends bearer token and idempotency key, retries idempotent GET once on 502', () async {
      final log = <http.Request>[];
      var calls = 0;
      final client = MockClient((req) async {
        log.add(req);
        if (req.url.path.endsWith('cart/index.php') && calls++ == 0) {
          return http.Response('bad gateway', 502);
        }
        return env({
          'items': [],
          'item_count': 0,
          'subtotal': '0.00',
          'all_available': true,
        });
      });
      final tokens = MemoryTokenStore();
      await tokens.write('secret-token-value-123456789012345678901234');
      final api = apiWith(client, tokens);
      await api.cart();
      expect(log.length, 2);
      expect(
        log.first.headers['Authorization'],
        'Bearer secret-token-value-123456789012345678901234',
      );
      await api.client.post(
        'checkout/place-order.php',
        body: {'address_id': 1},
        idempotencyKey: 'k-1234567890abcdef',
      );
      expect(log.last.headers['Idempotency-Key'], 'k-1234567890abcdef');
      expect(log.last.headers['Content-Type'], startsWith('application/json'));
    });

    test('does not retry non-idempotent POST', () async {
      var calls = 0;
      final api = apiWith(
        MockClient((_) async {
          calls++;
          return http.Response('bad gateway', 502);
        }),
        MemoryTokenStore(),
      );
      await expectLater(
        api.client.post('cart/add.php', body: {}),
        throwsA(isA<ApiException>()),
      );
      expect(calls, 1);
    });

    test('field errors and maintenance callback', () async {
      final api = apiWith(
        MockClient(
          (_) async =>
              env(null, status: 503, success: false, code: 'MAINTENANCE_MODE'),
        ),
        MemoryTokenStore(),
      );
      var flagged = false;
      api.client.onMaintenance = (_) => flagged = true;
      await expectLater(
        api.cart(),
        throwsA(
          isA<ApiException>().having(
            (e) => e.isMaintenance,
            'maintenance',
            true,
          ),
        ),
      );
      expect(flagged, isTrue);
      final api2 = apiWith(
        MockClient(
          (_) async => env(
            null,
            status: 422,
            success: false,
            code: 'VALIDATION_ERROR',
            errors: {'pincode': 'Enter a valid 6-digit pincode.'},
          ),
        ),
        MemoryTokenStore(),
      );
      try {
        await api2.createAddress({});
        fail('expected error');
      } on ApiException catch (e) {
        expect(e.field('pincode'), 'Enter a valid 6-digit pincode.');
      }
    });
  });

  group('Models & formatting', () {
    test('null-safe parsing keeps money as strings', () {
      final p = Product.fromJson({
        'id': '3',
        'name': null,
        'price': 12,
        'effective_price': 'bad',
      });
      expect(p.id, 3);
      expect(p.name, '');
      expect(p.price, '12.00');
      expect(p.effectivePrice, '0.00');
      expect(p.images, isEmpty);
      final cart = Cart.fromJson(null);
      expect(cart.items, isEmpty);
      expect(inr('1234567.5'), '₹12,34,567.50');
      expect(
        htmlToText('<p>Hi &amp; bye</p><ul><li>One</li></ul>'),
        'Hi & bye\n• One',
      );
    });

    test('phone normalization', () {
      expect(AuthProvider.normalizePhone('98765 43210'), '+919876543210');
      expect(AuthProvider.normalizePhone('+1 415 555 2671'), '+14155552671');
      expect(AuthProvider.normalizePhone('12345'), isNull);
    });
  });

  group('Auth', () {
    test('OTP login stores token securely and logout clears it', () async {
      final tokens = MemoryTokenStore();
      final api = apiWith(fakeServer(), tokens);
      final auth = AuthProvider(api, tokens);
      await auth.sendOtp('+919876543210', otpMode: 'dummy');
      await expectLater(
        auth.verifyOtp('000000', otpMode: 'dummy'),
        throwsA(isA<ApiException>()),
      );
      expect(await tokens.read(), isNull);
      await auth.verifyOtp('123456', otpMode: 'dummy');
      expect(auth.isSignedIn, isTrue);
      expect(await tokens.read(), startsWith('tok_'));
      await auth.logout();
      expect(auth.isSignedIn, isFalse);
      expect(await tokens.read(), isNull);
    });
  });

  testWidgets('home renders featured products and bottom navigation', (
    tester,
  ) async {
    await tester.pumpWidget(
      ManasFreshApp(
        api: apiWith(fakeServer(), MemoryTokenStore()),
        tokens: MemoryTokenStore(),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('Featured products'), findsOneWidget);
    expect(find.text('Organic Honey 1'), findsOneWidget);
    expect(find.text('Cart'), findsWidgets);
    await tester.tap(find.text('Cart').last);
    await tester.pumpAndSettle();
    expect(find.text('Sign in to see your cart.'), findsOneWidget);
  });

  testWidgets('maintenance mode shows maintenance screen', (tester) async {
    await tester.pumpWidget(
      ManasFreshApp(
        api: apiWith(fakeServer(maintenance: true), MemoryTokenStore()),
        tokens: MemoryTokenStore(),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text("We'll be back soon"), findsOneWidget);
  });
}
