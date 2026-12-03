import 'json.dart';

class Paged<T> {
  Paged({
    required this.items,
    required this.page,
    required this.pageSize,
    required this.total,
    required this.totalPages,
  });

  factory Paged.fromJson(dynamic json, T Function(Map<String, dynamic>) parse) {
    final m = J.map(json);
    return Paged(
      items: J.list(m['items']).map((e) => parse(J.map(e))).toList(),
      page: J.integer(m, 'page', 1),
      pageSize: J.integer(m, 'page_size', 20),
      total: J.integer(m, 'total'),
      totalPages: J.integer(m, 'total_pages'),
    );
  }

  final List<T> items;
  final int page;
  final int pageSize;
  final int total;
  final int totalPages;

  bool get hasMore => page < totalPages;
}

class AppUser {
  AppUser({
    required this.id,
    required this.phone,
    this.name,
    this.email,
    required this.walletBalance,
    required this.profileComplete,
  });

  factory AppUser.fromJson(Map<String, dynamic> m) => AppUser(
    id: J.integer(m, 'id'),
    phone: J.str(m, 'phone'),
    name: J.strOrNull(m, 'name'),
    email: J.strOrNull(m, 'email'),
    walletBalance: J.money(m, 'wallet_balance'),
    profileComplete: J.boolean(m, 'profile_complete'),
  );

  final int id;
  final String phone;
  final String? name;
  final String? email;
  final String walletBalance;
  final bool profileComplete;
}

class PublicSettings {
  PublicSettings(this.raw);

  factory PublicSettings.fromJson(Map<String, dynamic> m) => PublicSettings(m);

  final Map<String, dynamic> raw;

  String get siteName => J.str(raw, 'site_name', 'ManasFresh');
  String get tagline => J.str(raw, 'site_tagline');
  bool get maintenance => J.boolean(raw, 'maintenance_mode');
  bool get customerPanelEnabled =>
      J.boolean(raw, 'customer_panel_enabled', true);
  String get otpMode => J.str(raw, 'otp_mode', 'disabled');
  int get resendCooldown => J.integer(raw, 'otp_resend_cooldown_seconds', 60);
  List<String> get paymentMethods =>
      J.list(raw['payment_methods']).map((e) => '$e').toList();
  String get walletMin => J.str(raw, 'wallet_min_addition', '100');
  String get walletMax => J.str(raw, 'wallet_max_addition', '100000');
}

class Category {
  Category({
    required this.id,
    required this.name,
    required this.slug,
    this.description,
    this.imageUrl,
    required this.productCount,
  });

  factory Category.fromJson(Map<String, dynamic> m) => Category(
    id: J.integer(m, 'id'),
    name: J.str(m, 'name'),
    slug: J.str(m, 'slug'),
    description: J.strOrNull(m, 'description'),
    imageUrl: J.strOrNull(m, 'image_url'),
    productCount: J.integer(m, 'product_count'),
  );

  final int id;
  final String name;
  final String slug;
  final String? description;
  final String? imageUrl;
  final int productCount;
}

class Product {
  Product({
    required this.id,
    required this.sku,
    required this.name,
    required this.slug,
    this.shortDescription,
    required this.price,
    this.salePrice,
    required this.effectivePrice,
    required this.gstPercent,
    required this.inStock,
    required this.lowStock,
    required this.stockAvailable,
    this.imageUrl,
    required this.images,
    this.categoryName,
    this.descriptionHtml,
    this.weightKg,
  });

  factory Product.fromJson(Map<String, dynamic> m) => Product(
    id: J.integer(m, 'id'),
    sku: J.str(m, 'sku'),
    name: J.str(m, 'name'),
    slug: J.str(m, 'slug'),
    shortDescription: J.strOrNull(m, 'short_description'),
    price: J.money(m, 'price'),
    salePrice: m['sale_price'] == null ? null : J.money(m, 'sale_price'),
    effectivePrice: J.money(m, 'effective_price'),
    gstPercent: J.str(m, 'gst_percent', '0.00'),
    inStock: J.boolean(m, 'in_stock'),
    lowStock: J.boolean(m, 'low_stock'),
    stockAvailable: J.integer(m, 'stock_available'),
    imageUrl: J.strOrNull(m, 'image_url'),
    images: J.list(m['images']).map((e) => '$e').toList(),
    categoryName: J.strOrNull(J.map(m['category']), 'name'),
    descriptionHtml: J.strOrNull(m, 'description'),
    weightKg: J.strOrNull(m, 'weight_kg'),
  );

  final int id;
  final String sku;
  final String name;
  final String slug;
  final String? shortDescription;
  final String price;
  final String? salePrice;
  final String effectivePrice;
  final String gstPercent;
  final bool inStock;
  final bool lowStock;
  final int stockAvailable;
  final String? imageUrl;
  final List<String> images;
  final String? categoryName;
  final String? descriptionHtml;
  final String? weightKg;
}

class CartItem {
  CartItem({
    required this.product,
    required this.quantity,
    required this.unitPrice,
    required this.lineTotal,
    required this.available,
    this.issue,
  });

  factory CartItem.fromJson(Map<String, dynamic> m) => CartItem(
    product: Product.fromJson(J.map(m['product'])),
    quantity: J.integer(m, 'quantity', 1),
    unitPrice: J.money(m, 'unit_price'),
    lineTotal: J.money(m, 'line_total'),
    available: J.boolean(m, 'available', true),
    issue: J.strOrNull(m, 'issue'),
  );

  final Product product;
  final int quantity;
  final String unitPrice;
  final String lineTotal;
  final bool available;
  final String? issue;
}

class Cart {
  Cart({
    required this.items,
    required this.itemCount,
    required this.subtotal,
    required this.allAvailable,
  });

  factory Cart.empty() =>
      Cart(items: const [], itemCount: 0, subtotal: '0.00', allAvailable: true);

  factory Cart.fromJson(dynamic json) {
    final m = J.map(json);
    return Cart(
      items: J
          .list(m['items'])
          .map((e) => CartItem.fromJson(J.map(e)))
          .toList(),
      itemCount: J.integer(m, 'item_count'),
      subtotal: J.money(m, 'subtotal'),
      allAvailable: J.boolean(m, 'all_available', true),
    );
  }

  final List<CartItem> items;
  final int itemCount;
  final String subtotal;
  final bool allAvailable;
}

class Address {
  Address({
    required this.id,
    required this.name,
    required this.phone,
    required this.line1,
    this.line2,
    this.landmark,
    required this.city,
    required this.state,
    required this.pincode,
    required this.type,
    required this.isDefault,
  });

  factory Address.fromJson(Map<String, dynamic> m) => Address(
    id: J.integer(m, 'id'),
    name: J.str(m, 'name'),
    phone: J.str(m, 'phone'),
    line1: J.str(m, 'address_line1'),
    line2: J.strOrNull(m, 'address_line2'),
    landmark: J.strOrNull(m, 'landmark'),
    city: J.str(m, 'city'),
    state: J.str(m, 'state'),
    pincode: J.str(m, 'pincode'),
    type: J.str(m, 'address_type', 'home'),
    isDefault: J.boolean(m, 'is_default'),
  );

  final int id;
  final String name;
  final String phone;
  final String line1;
  final String? line2;
  final String? landmark;
  final String city;
  final String state;
  final String pincode;
  final String type;
  final bool isDefault;

  String get oneLine =>
      '${[line1, line2, landmark, city, state].whereType<String>().where((s) => s.isNotEmpty).join(', ')} — $pincode';

  Map<String, dynamic> toJson() => {
    'name': name,
    'phone': phone,
    'address_line1': line1,
    'address_line2': line2,
    'landmark': landmark,
    'city': city,
    'state': state,
    'pincode': pincode,
    'address_type': type,
    'is_default': isDefault,
  };
}

class PaymentOption {
  PaymentOption({
    required this.method,
    required this.available,
    this.reason,
    this.finalAmount,
    this.shippingCost,
  });

  factory PaymentOption.fromJson(Map<String, dynamic> m) => PaymentOption(
    method: J.str(m, 'method'),
    available: J.boolean(m, 'available'),
    reason: J.strOrNull(m, 'reason'),
    finalAmount: m['final_amount'] == null ? null : J.money(m, 'final_amount'),
    shippingCost: m['shipping_cost'] == null
        ? null
        : J.money(m, 'shipping_cost'),
  );

  final String method;
  final bool available;
  final String? reason;
  final String? finalAmount;
  final String? shippingCost;
}

class Quote {
  Quote(this.raw);

  factory Quote.fromJson(dynamic json) => Quote(J.map(json));

  final Map<String, dynamic> raw;

  String get subtotal => J.money(raw, 'subtotal');
  String get taxable => J.money(raw, 'taxable_amount');
  String get tax => J.money(raw, 'tax_amount');
  String get cgst => J.money(raw, 'cgst_amount');
  String get sgst => J.money(raw, 'sgst_amount');
  String get igst => J.money(raw, 'igst_amount');
  String get shippingCost => J.money(raw, 'shipping_cost');
  String get discount => J.money(raw, 'discount_amount');
  String get finalAmount => J.money(raw, 'final_amount');
  String get taxType => J.str(raw, 'tax_type', 'none');
  String get paymentMethod => J.str(raw, 'payment_method');
  Map<String, dynamic> get shipping => J.map(raw['shipping']);
  List<PaymentOption> get paymentOptions => J
      .list(raw['available_payment_methods'])
      .map((e) => PaymentOption.fromJson(J.map(e)))
      .toList();
}

class OrderItem {
  OrderItem({
    required this.name,
    required this.sku,
    required this.quantity,
    required this.unitPrice,
    required this.total,
    required this.gstPercent,
  });

  factory OrderItem.fromJson(Map<String, dynamic> m) => OrderItem(
    name: J.str(m, 'name'),
    sku: J.str(m, 'sku'),
    quantity: J.integer(m, 'quantity'),
    unitPrice: J.money(m, 'unit_price'),
    total: J.money(m, 'total'),
    gstPercent: J.str(m, 'gst_percent', '0.00'),
  );

  final String name;
  final String sku;
  final int quantity;
  final String unitPrice;
  final String total;
  final String gstPercent;
}

class StatusEvent {
  StatusEvent({required this.type, required this.to, this.note, this.at});

  factory StatusEvent.fromJson(Map<String, dynamic> m) => StatusEvent(
    type: J.str(m, 'type'),
    to: J.str(m, 'to'),
    note: J.strOrNull(m, 'note'),
    at: J.date(m, 'at'),
  );

  final String type;
  final String to;
  final String? note;
  final DateTime? at;
}

class Order {
  Order(this.raw);

  factory Order.fromJson(dynamic json) => Order(J.map(json));

  final Map<String, dynamic> raw;

  int get id => J.integer(raw, 'id');
  String get number => J.str(raw, 'order_number');
  String get orderStatus => J.str(raw, 'order_status');
  String get paymentStatus => J.str(raw, 'payment_status');
  String get paymentMethod => J.str(raw, 'payment_method');
  String get subtotal => J.money(raw, 'subtotal');
  String get shippingCost => J.money(raw, 'shipping_cost');
  String get taxable => J.money(raw, 'taxable_amount');
  String get cgst => J.money(raw, 'cgst_amount');
  String get sgst => J.money(raw, 'sgst_amount');
  String get igst => J.money(raw, 'igst_amount');
  String get finalAmount => J.money(raw, 'final_amount');
  int get itemCount => J.integer(raw, 'item_count');
  DateTime? get createdAt => J.date(raw, 'created_at');
  bool get canUploadProof => J.boolean(raw, 'can_upload_proof');
  bool get canCancel => J.boolean(raw, 'can_cancel');
  String? get invoiceNumber => J.strOrNull(raw, 'invoice_number');
  String? get documentType => J.strOrNull(raw, 'document_type');
  String? get trackingNumber => J.strOrNull(raw, 'tracking_number');
  String? get courierName => J.strOrNull(raw, 'courier_name');
  Map<String, dynamic> get address => J.map(raw['shipping_address']);
  Map<String, dynamic> get paymentInstructions =>
      J.map(raw['payment_instructions']);
  List<OrderItem> get items =>
      J.list(raw['items']).map((e) => OrderItem.fromJson(J.map(e))).toList();
  List<StatusEvent> get history => J
      .list(raw['status_history'])
      .map((e) => StatusEvent.fromJson(J.map(e)))
      .toList();
}

class WalletTx {
  WalletTx({
    required this.type,
    required this.amount,
    required this.description,
    required this.balanceAfter,
    this.createdAt,
  });

  factory WalletTx.fromJson(Map<String, dynamic> m) => WalletTx(
    type: J.str(m, 'type'),
    amount: J.money(m, 'amount'),
    description: J.str(m, 'description'),
    balanceAfter: J.money(m, 'balance_after'),
    createdAt: J.date(m, 'created_at'),
  );

  final String type;
  final String amount;
  final String description;
  final String balanceAfter;
  final DateTime? createdAt;
}

class WalletRequest {
  WalletRequest({
    required this.amount,
    required this.status,
    this.note,
    this.createdAt,
  });

  factory WalletRequest.fromJson(Map<String, dynamic> m) => WalletRequest(
    amount: J.money(m, 'amount'),
    status: J.str(m, 'status'),
    note: J.strOrNull(m, 'admin_notes') ?? J.strOrNull(m, 'reference_note'),
    createdAt: J.date(m, 'created_at'),
  );

  final String amount;
  final String status;
  final String? note;
  final DateTime? createdAt;
}

class WalletSummary {
  WalletSummary({
    required this.balance,
    required this.enabled,
    required this.minAddition,
    required this.maxAddition,
    required this.transactions,
    required this.requests,
    required this.instructions,
    required this.hasMore,
  });

  factory WalletSummary.fromJson(dynamic json) {
    final m = J.map(json);
    return WalletSummary(
      balance: J.money(m, 'balance'),
      enabled: J.boolean(m, 'wallet_enabled'),
      minAddition: J.money(m, 'min_addition'),
      maxAddition: J.money(m, 'max_addition'),
      transactions: J
          .list(m['items'])
          .map((e) => WalletTx.fromJson(J.map(e)))
          .toList(),
      requests: J
          .list(m['recent_requests'])
          .map((e) => WalletRequest.fromJson(J.map(e)))
          .toList(),
      instructions: J.map(m['payment_instructions']),
      hasMore: J.integer(m, 'page') < J.integer(m, 'total_pages'),
    );
  }

  final String balance;
  final bool enabled;
  final String minAddition;
  final String maxAddition;
  final List<WalletTx> transactions;
  final List<WalletRequest> requests;
  final Map<String, dynamic> instructions;
  final bool hasMore;
}

class Slide {
  Slide({required this.title, this.subtitle, this.imageUrl});

  factory Slide.fromJson(Map<String, dynamic> m) => Slide(
    title: J.str(m, 'title'),
    subtitle: J.strOrNull(m, 'subtitle'),
    imageUrl: J.strOrNull(m, 'image_url'),
  );

  final String title;
  final String? subtitle;
  final String? imageUrl;
}

class BlogPost {
  BlogPost({
    required this.id,
    required this.title,
    required this.excerpt,
    this.imageUrl,
    this.publishedAt,
    this.contentHtml,
  });

  factory BlogPost.fromJson(Map<String, dynamic> m) => BlogPost(
    id: J.integer(m, 'id'),
    title: J.str(m, 'title'),
    excerpt: J.str(m, 'excerpt'),
    imageUrl: J.strOrNull(m, 'image_url'),
    publishedAt: J.date(m, 'published_at'),
    contentHtml: J.strOrNull(m, 'content_html'),
  );

  final int id;
  final String title;
  final String excerpt;
  final String? imageUrl;
  final DateTime? publishedAt;
  final String? contentHtml;
}

class HomeData {
  HomeData({
    required this.slides,
    required this.categories,
    required this.featured,
  });

  factory HomeData.fromJson(dynamic json) {
    final m = J.map(json);
    return HomeData(
      slides: J.list(m['slides']).map((e) => Slide.fromJson(J.map(e))).toList(),
      categories: J
          .list(m['categories'])
          .map((e) => Category.fromJson(J.map(e)))
          .toList(),
      featured: J
          .list(m['featured_products'])
          .map((e) => Product.fromJson(J.map(e)))
          .toList(),
    );
  }

  final List<Slide> slides;
  final List<Category> categories;
  final List<Product> featured;
}
