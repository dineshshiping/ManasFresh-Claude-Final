import 'dart:io';

import '../models/json.dart';
import '../models/models.dart';
import 'api_client.dart';

/// Typed wrapper over the same endpoint contract used by the web storefront.
class ManasFreshApi {
  ManasFreshApi(this.client);

  final ApiClient client;

  // ---- init / content
  Future<PublicSettings> settings() async =>
      PublicSettings.fromJson(J.map(await client.get('init/settings.php')));
  Future<HomeData> home() async =>
      HomeData.fromJson(await client.get('init/home.php'));
  Future<Map<String, dynamic>> about() async =>
      J.map(await client.get('init/about.php'));
  Future<Paged<BlogPost>> blogs({int page = 1}) async => Paged.fromJson(
    await client.get(
      'init/blogs.php',
      query: {'page': '$page', 'page_size': '20'},
    ),
    BlogPost.fromJson,
  );
  Future<BlogPost> blog(int id) async => BlogPost.fromJson(
    J.map(await client.get('init/blog.php', query: {'id': '$id'})),
  );

  // ---- catalog
  Future<List<Category>> categories() async => J
      .list(J.map(await client.get('catalog/categories.php'))['items'])
      .map((e) => Category.fromJson(J.map(e)))
      .toList();
  Future<Paged<Product>> products({
    String? query,
    int? categoryId,
    String sort = 'newest',
    int page = 1,
    bool inStock = false,
  }) async => Paged.fromJson(
    await client.get(
      'catalog/products.php',
      query: {
        'q': query,
        'category_id': categoryId?.toString(),
        'sort': sort,
        'page': '$page',
        'page_size': '20',
        'in_stock': inStock ? '1' : null,
      },
    ),
    Product.fromJson,
  );
  Future<Product> product(int id) async => Product.fromJson(
    J.map(await client.get('catalog/product.php', query: {'id': '$id'})),
  );

  // ---- auth
  Future<Map<String, dynamic>> requestOtp(
    String phone, {
    String purpose = 'login',
  }) async => J.map(
    await client.post(
      'auth/request-otp.php',
      body: {'phone': phone, 'purpose': purpose},
    ),
  );
  Future<Map<String, dynamic>> verifyOtp(
    String challengeId,
    String phone,
    String otp,
    String device,
  ) async => J.map(
    await client.post(
      'auth/verify-otp.php',
      body: {
        'challenge_id': challengeId,
        'phone': phone,
        'otp': otp,
        'client': 'app',
        'device_name': device,
      },
    ),
  );
  Future<Map<String, dynamic>> firebaseExchange(
    String idToken,
    String device,
  ) async => J.map(
    await client.post(
      'auth/firebase-exchange.php',
      body: {'id_token': idToken, 'client': 'app', 'device_name': device},
    ),
  );
  Future<AppUser> verifyToken() async => AppUser.fromJson(
    J.map(J.map(await client.get('auth/verify-token.php'))['user']),
  );
  Future<void> logout() async => client.post('auth/logout.php');
  Future<void> logoutAll(String challengeId, String otp) async => client.post(
    'auth/logout-all.php',
    body: {'challenge_id': challengeId, 'otp': otp},
  );

  // ---- profile
  Future<AppUser> profile() async =>
      AppUser.fromJson(J.map(await client.get('user/profile.php')));
  Future<AppUser> updateProfile({required String name, String? email}) async =>
      AppUser.fromJson(
        J.map(
          await client.patch(
            'user/profile.php',
            body: {
              'name': name,
              'email': (email == null || email.isEmpty) ? null : email,
            },
          ),
        ),
      );
  Future<Map<String, dynamic>> changePhone(
    String challengeId,
    String phone,
    String otp,
  ) async => J.map(
    await client.post(
      'user/change-phone.php',
      body: {'challenge_id': challengeId, 'phone': phone, 'otp': otp},
    ),
  );

  // ---- addresses
  Future<List<Address>> addresses() async => J
      .list(J.map(await client.get('user/addresses.php'))['items'])
      .map((e) => Address.fromJson(J.map(e)))
      .toList();
  Future<Address> createAddress(Map<String, dynamic> body) async =>
      Address.fromJson(
        J.map(await client.post('user/addresses.php', body: body)),
      );
  Future<Address> updateAddress(int id, Map<String, dynamic> body) async =>
      Address.fromJson(
        J.map(
          await client.patch(
            'user/addresses.php',
            body: body,
            query: {'id': '$id'},
          ),
        ),
      );
  Future<void> deleteAddress(int id) async =>
      client.delete('user/addresses.php', query: {'id': '$id'});

  // ---- cart
  Future<Cart> cart() async =>
      Cart.fromJson(await client.get('cart/index.php'));
  Future<Cart> addToCart(int productId, int qty) async => Cart.fromJson(
    await client.post(
      'cart/add.php',
      body: {'product_id': productId, 'quantity': qty},
    ),
  );
  Future<Cart> updateCart(int productId, int qty) async => Cart.fromJson(
    await client.patch(
      'cart/update.php',
      body: {'product_id': productId, 'quantity': qty},
    ),
  );
  Future<Cart> removeFromCart(int productId) async => Cart.fromJson(
    await client.delete('cart/remove.php', query: {'product_id': '$productId'}),
  );

  // ---- checkout
  Future<Quote> quote(int addressId, String? method) async => Quote.fromJson(
    await client.post(
      'checkout/quote.php',
      body: {'address_id': addressId, 'payment_method': ?method},
    ),
  );
  Future<Order> placeOrder(
    int addressId,
    String method,
    String idempotencyKey, {
    String? notes,
  }) async => Order.fromJson(
    await client.post(
      'checkout/place-order.php',
      body: {
        'address_id': addressId,
        'payment_method': method,
        if (notes != null && notes.isNotEmpty) 'notes': notes,
      },
      idempotencyKey: idempotencyKey,
    ),
  );
  Future<Order> uploadProof(
    int orderId,
    File file, {
    String? reference,
  }) async => Order.fromJson(
    await client.upload(
      'checkout/payment-proof.php',
      fields: {
        'order_id': '$orderId',
        if (reference != null && reference.isNotEmpty)
          'bank_reference': reference,
      },
      file: file,
    ),
  );
  Future<Order> cancelOrder(
    int orderId,
    String idempotencyKey, {
    String? reason,
  }) async => Order.fromJson(
    await client.post(
      'checkout/cancel.php',
      body: {'order_id': orderId, 'reason': ?reason},
      idempotencyKey: idempotencyKey,
    ),
  );

  // ---- orders
  Future<Paged<Order>> orders({int page = 1}) async => Paged.fromJson(
    await client.get(
      'user/orders.php',
      query: {'page': '$page', 'page_size': '20'},
    ),
    (m) => Order(m),
  );
  Future<Order> order(int id) async =>
      Order.fromJson(await client.get('user/order.php', query: {'id': '$id'}));

  // ---- wallet
  Future<WalletSummary> wallet({int page = 1}) async => WalletSummary.fromJson(
    await client.get(
      'wallet/transactions.php',
      query: {'page': '$page', 'page_size': '20'},
    ),
  );
  Future<void> walletRequest(
    String amount,
    File file,
    String idempotencyKey, {
    String? note,
  }) async => client.upload(
    'wallet/requests.php',
    fields: {
      'amount': amount,
      if (note != null && note.isNotEmpty) 'reference_note': note,
    },
    file: file,
    idempotencyKey: idempotencyKey,
  );
}
