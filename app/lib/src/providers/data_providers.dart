import 'dart:io';

import 'package:flutter/foundation.dart' hide Category;

import '../core/api_client.dart';
import '../core/api_exception.dart';
import '../core/manasfresh_api.dart';
import '../models/models.dart';
import 'base.dart';

class SettingsProvider extends ChangeNotifier with LoadState {
  SettingsProvider(this.api) {
    api.client.onMaintenance = (_) => setMaintenance(true);
  }

  final ManasFreshApi api;
  PublicSettings? settings;
  bool maintenance = false;

  Future<void> load() async {
    final s = await guard(api.settings);
    if (s != null) {
      settings = s;
      maintenance = s.maintenance;
    }
  }

  void setMaintenance(bool value) {
    if (maintenance != value) {
      maintenance = value;
      notifyListeners();
    }
  }
}

class CatalogProvider extends ChangeNotifier with LoadState {
  CatalogProvider(this.api);

  final ManasFreshApi api;
  HomeData? home;
  List<Category> categories = [];
  final List<Product> products = [];
  int _page = 1;
  bool hasMore = false;
  bool loadingMore = false;
  String? query;
  int? categoryId;
  String sort = 'newest';

  Future<void> loadHome() async {
    final h = await guard(api.home);
    if (h != null) {
      home = h;
      categories = h.categories;
    }
  }

  Future<void> loadCategories() async {
    final c = await guard(api.categories);
    if (c != null) categories = c;
  }

  Future<void> search({String? q, int? category, String? sortBy}) async {
    query = q;
    categoryId = category;
    sort = sortBy ?? sort;
    _page = 1;
    final r = await guard(
      () => api.products(query: query, categoryId: categoryId, sort: sort),
    );
    products.clear();
    if (r != null) {
      products.addAll(r.items);
      hasMore = r.hasMore;
    }
  }

  Future<void> loadMore() async {
    if (!hasMore || loadingMore) return;
    loadingMore = true;
    notifyListeners();
    try {
      final r = await api.products(
        query: query,
        categoryId: categoryId,
        sort: sort,
        page: _page + 1,
      );
      _page = r.page;
      products.addAll(r.items);
      hasMore = r.hasMore;
    } on ApiException catch (e) {
      error = e;
    } finally {
      loadingMore = false;
      notifyListeners();
    }
  }
}

class CartProvider extends ChangeNotifier with LoadState {
  CartProvider(this.api);

  final ManasFreshApi api;
  Cart cart = Cart.empty();

  int get count => cart.itemCount;

  Future<void> load() async {
    final c = await guard(api.cart);
    if (c != null) cart = c;
  }

  Future<void> add(int productId, int qty) async {
    cart = await api.addToCart(productId, qty);
    notifyListeners();
  }

  Future<void> update(int productId, int qty) async {
    cart = await api.updateCart(productId, qty);
    notifyListeners();
  }

  Future<void> remove(int productId) async {
    cart = await api.removeFromCart(productId);
    notifyListeners();
  }

  void reset() {
    cart = Cart.empty();
    status = LoadStatus.idle;
    notifyListeners();
  }
}

class AddressProvider extends ChangeNotifier with LoadState {
  AddressProvider(this.api);

  final ManasFreshApi api;
  List<Address> items = [];

  Address? get defaultAddress => items.isEmpty
      ? null
      : items.firstWhere((a) => a.isDefault, orElse: () => items.first);

  Future<void> load() async {
    final r = await guard(api.addresses);
    if (r != null) items = r;
  }

  Future<void> save(int? id, Map<String, dynamic> body) async {
    if (id == null) {
      await api.createAddress(body);
    } else {
      await api.updateAddress(id, body);
    }
    await load();
  }

  Future<void> delete(int id) async {
    await api.deleteAddress(id);
    await load();
  }
}

class OrdersProvider extends ChangeNotifier with LoadState {
  OrdersProvider(this.api);

  final ManasFreshApi api;
  final List<Order> orders = [];
  int _page = 1;
  bool hasMore = false;

  Future<void> load() async {
    _page = 1;
    final r = await guard(() => api.orders());
    orders.clear();
    if (r != null) {
      orders.addAll(r.items);
      hasMore = r.hasMore;
    }
  }

  Future<void> loadMore() async {
    if (!hasMore) return;
    final r = await api.orders(page: _page + 1);
    _page = r.page;
    orders.addAll(r.items);
    hasMore = r.hasMore;
    notifyListeners();
  }

  Future<Order> detail(int id) => api.order(id);

  /// Places the order; the same idempotency key must be reused when retrying this attempt.
  Future<Order> place(
    int addressId,
    String method,
    String key, {
    String? notes,
  }) async {
    final o = await api.placeOrder(addressId, method, key, notes: notes);
    await load();
    return o;
  }

  Future<Order> cancel(int id, String key) async {
    final o = await api.cancelOrder(id, key);
    await load();
    return o;
  }

  Future<Order> uploadProof(int id, File file, String? reference) =>
      api.uploadProof(id, file, reference: reference);
}

class WalletProvider extends ChangeNotifier with LoadState {
  WalletProvider(this.api);

  final ManasFreshApi api;
  WalletSummary? summary;
  String? _pendingKey;

  Future<void> load() async {
    final r = await guard(api.wallet);
    if (r != null) summary = r;
  }

  Future<void> requestRecharge(String amount, File file, {String? note}) async {
    _pendingKey ??= ApiClient.newIdempotencyKey();
    await api.walletRequest(amount, file, _pendingKey!, note: note);
    _pendingKey = null;
    await load();
  }

  void discardPending() => _pendingKey = null;
}

class ContentProvider extends ChangeNotifier with LoadState {
  ContentProvider(this.api);

  final ManasFreshApi api;
  final List<BlogPost> posts = [];
  Map<String, dynamic>? about;

  Future<void> loadBlogs() async {
    final r = await guard(() => api.blogs());
    posts.clear();
    if (r != null) posts.addAll(r.items);
  }

  Future<BlogPost> post(int id) => api.blog(id);

  Future<void> loadAbout() async {
    final r = await guard(api.about);
    if (r != null) about = r;
  }
}
