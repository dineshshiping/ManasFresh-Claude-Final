import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../core/api_client.dart';
import '../core/api_exception.dart';
import '../core/manasfresh_api.dart';
import '../models/models.dart';
import '../providers/auth_provider.dart';
import '../providers/base.dart';
import '../providers/data_providers.dart';
import '../widgets/common.dart';
import 'account_screens.dart';
import 'catalog_screens.dart';
import 'order_screens.dart';

class CartScreen extends StatelessWidget {
  const CartScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final cartP = context.watch<CartProvider>();
    Widget body;
    if (!auth.isSignedIn) {
      body = EmptyView(
        icon: Icons.lock_outline,
        message: 'Sign in to see your cart.',
        action: 'Sign in',
        onAction: () => requireLogin(context).then((ok) {
          if (ok && context.mounted) context.read<CartProvider>().load();
        }),
      );
    } else if (cartP.status == LoadStatus.idle) {
      WidgetsBinding.instance.addPostFrameCallback((_) => cartP.load());
      body = const LoadingView();
    } else if (cartP.status == LoadStatus.error && cartP.cart.items.isEmpty) {
      body = ErrorView(message: cartP.error!.message, onRetry: cartP.load);
    } else if (cartP.isLoading && cartP.cart.items.isEmpty) {
      body = const LoadingView();
    } else if (cartP.cart.items.isEmpty) {
      body = const EmptyView(
        icon: Icons.shopping_basket_outlined,
        message: 'Your cart is empty.',
      );
    } else {
      final cart = cartP.cart;
      body = Column(
        children: [
          Expanded(
            child: RefreshIndicator(
              onRefresh: cartP.load,
              child: ListView.separated(
                itemCount: cart.items.length,
                separatorBuilder: (_, _) => const Divider(height: 1),
                itemBuilder: (ctx, i) => _CartTile(item: cart.items[i]),
              ),
            ),
          ),
          SafeArea(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                children: [
                  AmountRow(
                    'Subtotal (${cart.itemCount} items, incl. GST)',
                    cart.subtotal,
                    bold: true,
                  ),
                  const Text(
                    'Shipping is calculated at checkout from your pincode.',
                    style: TextStyle(fontSize: 12),
                  ),
                  const SizedBox(height: 8),
                  SizedBox(
                    width: double.infinity,
                    child: FilledButton(
                      onPressed: cart.allAvailable
                          ? () => Navigator.push(
                              context,
                              MaterialPageRoute(
                                builder: (_) => const CheckoutScreen(),
                              ),
                            )
                          : null,
                      child: Text(
                        cart.allAvailable
                            ? 'Proceed to checkout'
                            : 'Fix unavailable items first',
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ],
      );
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Cart')),
      body: body,
    );
  }
}

class _CartTile extends StatelessWidget {
  const _CartTile({required this.item});

  final CartItem item;

  Future<void> _run(
    BuildContext context,
    Future<void> Function() action,
  ) async {
    try {
      await action();
    } on ApiException catch (e) {
      if (context.mounted) showMessage(context, e.message, error: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final cart = context.read<CartProvider>();
    final p = item.product;
    return ListTile(
      leading: SizedBox(
        width: 56,
        height: 56,
        child: ClipRRect(
          borderRadius: BorderRadius.circular(6),
          child: NetImage(p.imageUrl),
        ),
      ),
      title: Text(p.name),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text('${inr(item.unitPrice)} each · ${inr(item.lineTotal)}'),
          if (!item.available)
            Text(
              item.issue ?? 'Unavailable',
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
        ],
      ),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          IconButton(
            tooltip: 'Decrease quantity',
            icon: const Icon(Icons.remove_circle_outline),
            onPressed: item.quantity > 1
                ? () =>
                      _run(context, () => cart.update(p.id, item.quantity - 1))
                : null,
          ),
          Text('${item.quantity}', semanticsLabel: 'Quantity ${item.quantity}'),
          IconButton(
            tooltip: 'Increase quantity',
            icon: const Icon(Icons.add_circle_outline),
            onPressed: () =>
                _run(context, () => cart.update(p.id, item.quantity + 1)),
          ),
          IconButton(
            tooltip: 'Remove',
            icon: const Icon(Icons.delete_outline),
            onPressed: () async {
              if (await confirmDialog(
                context,
                'Remove item',
                'Remove ${p.name} from your cart?',
                confirm: 'Remove',
                destructive: true,
              )) {
                if (context.mounted) {
                  await _run(context, () => cart.remove(p.id));
                }
              }
            },
          ),
        ],
      ),
    );
  }
}

class CheckoutScreen extends StatefulWidget {
  const CheckoutScreen({super.key});

  @override
  State<CheckoutScreen> createState() => _CheckoutScreenState();
}

class _CheckoutScreenState extends State<CheckoutScreen> {
  int? _addressId;
  String? _method;
  Quote? _quote;
  String? _error;
  bool _quoting = false;
  bool _placing = false;
  String? _idempotencyKey; // kept across retries of the same attempt
  final _notes = TextEditingController();

  static const _labels = {
    'wallet': 'Wallet',
    'upi': 'UPI',
    'bank_transfer': 'Bank transfer',
    'cod': 'Cash on delivery',
  };

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      final a = context.read<AddressProvider>();
      await a.load();
      if (!mounted) return;
      setState(() => _addressId = a.defaultAddress?.id);
      await _requote();
    });
  }

  @override
  void dispose() {
    _notes.dispose();
    super.dispose();
  }

  Future<void> _requote() async {
    if (_addressId == null) return;
    setState(() {
      _quoting = true;
      _error = null;
      _idempotencyKey = null;
    });
    final api = context.read<ManasFreshApi>();
    try {
      final q = await api.quote(_addressId!, _method);
      _method ??= q.paymentOptions
          .where((o) => o.available)
          .map((o) => o.method)
          .firstOrNull;
      if (_method != null && _method != q.paymentMethod) {
        _quote = await api.quote(_addressId!, _method);
      } else {
        _quote = q;
      }
    } on ApiException catch (e) {
      _error = e.message;
      if (e.code == 'COD_NOT_AVAILABLE') _method = null;
    } finally {
      if (mounted) setState(() => _quoting = false);
    }
  }

  Future<void> _place() async {
    final q = _quote;
    if (q == null || _method == null || _addressId == null) return;
    final ok = await confirmDialog(
      context,
      'Place order',
      'Pay ${inr(q.finalAmount)} with ${_labels[_method] ?? _method}?',
      confirm: 'Place order',
    );
    if (!ok || !mounted) return;
    _idempotencyKey ??= ApiClient.newIdempotencyKey();
    setState(() => _placing = true);
    try {
      final order = await context.read<OrdersProvider>().place(
        _addressId!,
        _method!,
        _idempotencyKey!,
        notes: _notes.text.trim(),
      );
      if (!mounted) return;
      await context.read<CartProvider>().load();
      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => OrderScreen(orderId: order.id, justPlaced: true),
        ),
      );
    } on ApiException catch (e) {
      if (e.status == 409 || e.status == 422) {
        _idempotencyKey = null; // a changed request needs a new key
      }
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _placing = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final addresses = context.watch<AddressProvider>();
    final q = _quote;
    return Scaffold(
      appBar: AppBar(title: const Text('Checkout')),
      body: addresses.isLoading && addresses.items.isEmpty
          ? const LoadingView()
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  'Delivery address',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                if (addresses.items.isEmpty)
                  EmptyView(
                    icon: Icons.location_off_outlined,
                    message: 'Add a delivery address to continue.',
                    action: 'Add address',
                    onAction: () async {
                      await Navigator.push(
                        context,
                        MaterialPageRoute(
                          builder: (_) => const AddressFormScreen(),
                        ),
                      );
                      if (!context.mounted) return;
                      await context.read<AddressProvider>().load();
                      if (!context.mounted) return;
                      setState(
                        () => _addressId = context
                            .read<AddressProvider>()
                            .defaultAddress
                            ?.id,
                      );
                      await _requote();
                    },
                  ),
                RadioGroup<int>(
                  groupValue: _addressId,
                  onChanged: (v) {
                    setState(() => _addressId = v);
                    _requote();
                  },
                  child: Column(
                    children: [
                      for (final a in addresses.items)
                        RadioListTile<int>(
                          value: a.id,
                          title: Text(a.name),
                          subtitle: Text(a.oneLine),
                        ),
                    ],
                  ),
                ),
                const Divider(height: 32),
                Text(
                  'Payment method',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                if (q != null)
                  RadioGroup<String>(
                    groupValue: _method,
                    onChanged: (v) {
                      setState(() => _method = v);
                      _requote();
                    },
                    child: Column(
                      children: [
                        for (final o in q.paymentOptions)
                          RadioListTile<String>(
                            value: o.method,
                            enabled: o.available,
                            title: Text(_labels[o.method] ?? o.method),
                            subtitle: Text(
                              o.available
                                  ? (o.finalAmount != null
                                        ? 'Total ${inr(o.finalAmount)}'
                                        : '')
                                  : (o.reason ?? 'Unavailable'),
                            ),
                          ),
                      ],
                    ),
                  ),
                const Divider(height: 32),
                TextField(
                  controller: _notes,
                  maxLength: 500,
                  maxLines: 2,
                  decoration: const InputDecoration(
                    labelText: 'Notes (optional)',
                  ),
                ),
                if (_quoting) const LinearProgressIndicator(),
                if (q != null) ...[
                  AmountRow('Items (incl. GST)', q.subtotal),
                  AmountRow('  Taxable value', q.taxable),
                  if (q.taxType == 'igst') AmountRow('  IGST', q.igst),
                  if (q.taxType == 'cgst_sgst') ...[
                    AmountRow('  CGST', q.cgst),
                    AmountRow('  SGST', q.sgst),
                  ],
                  AmountRow(
                    'Shipping (${q.shipping['chargeable_weight_kg'] ?? ''} kg, ${q.shipping['zone_name'] ?? ''})',
                    q.shippingCost,
                  ),
                  AmountRow('Discount', q.discount),
                  const Divider(),
                  AmountRow('Total payable', q.finalAmount, bold: true),
                  if (q.shipping['estimated_delivery_days'] != null)
                    Text(
                      'Delivery in ${q.shipping['estimated_delivery_days']}',
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                ],
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: Text(
                      _error!,
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ),
                const SizedBox(height: 16),
                FilledButton(
                  onPressed:
                      (q != null &&
                          _method != null &&
                          !_quoting &&
                          !_placing &&
                          (q.paymentOptions
                                  .where((o) => o.method == _method)
                                  .firstOrNull
                                  ?.available ??
                              false))
                      ? _place
                      : null,
                  child: _placing
                      ? const SizedBox(
                          height: 20,
                          width: 20,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : const Text('Place order'),
                ),
                const SizedBox(height: 8),
                const Text(
                  'Totals are calculated by the server. Prices include GST; shipping is non-taxable.',
                  style: TextStyle(fontSize: 12),
                ),
              ],
            ),
    );
  }
}
