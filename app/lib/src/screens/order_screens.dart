import 'dart:io';

import 'package:image_picker/image_picker.dart';
import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../core/api_client.dart';
import '../core/api_exception.dart';
import '../models/json.dart';
import '../models/models.dart';
import '../providers/auth_provider.dart';
import '../providers/base.dart';
import '../providers/data_providers.dart';
import '../widgets/common.dart';
import 'catalog_screens.dart';

class OrdersScreen extends StatelessWidget {
  const OrdersScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final p = context.watch<OrdersProvider>();
    Widget body;
    if (!auth.isSignedIn) {
      body = EmptyView(
        icon: Icons.lock_outline,
        message: 'Sign in to see your orders.',
        action: 'Sign in',
        onAction: () => requireLogin(context),
      );
    } else if (p.status == LoadStatus.idle) {
      WidgetsBinding.instance.addPostFrameCallback((_) => p.load());
      body = const LoadingView();
    } else if (p.status == LoadStatus.error && p.orders.isEmpty) {
      body = ErrorView(message: p.error!.message, onRetry: p.load);
    } else if (p.isLoading && p.orders.isEmpty) {
      body = const LoadingView();
    } else if (p.orders.isEmpty) {
      body = const EmptyView(
        icon: Icons.receipt_long_outlined,
        message: 'No orders yet.',
      );
    } else {
      body = RefreshIndicator(
        onRefresh: p.load,
        child: ListView.separated(
          itemCount: p.orders.length + (p.hasMore ? 1 : 0),
          separatorBuilder: (_, _) => const Divider(height: 1),
          itemBuilder: (ctx, i) {
            if (i >= p.orders.length) {
              return TextButton(
                onPressed: p.loadMore,
                child: const Text('Load more'),
              );
            }
            final o = p.orders[i];
            return ListTile(
              title: Text(o.number),
              subtitle: Text(
                '${formatDate(o.createdAt)} · ${o.itemCount} item(s)\n${humanize(o.paymentMethod)}: ${humanize(o.paymentStatus)}',
              ),
              isThreeLine: true,
              trailing: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  Text(
                    inr(o.finalAmount),
                    style: const TextStyle(fontWeight: FontWeight.bold),
                  ),
                  Text(humanize(o.orderStatus)),
                ],
              ),
              onTap: () => Navigator.push(
                ctx,
                MaterialPageRoute(builder: (_) => OrderScreen(orderId: o.id)),
              ),
            );
          },
        ),
      );
    }
    return Scaffold(
      appBar: AppBar(title: const Text('My orders')),
      body: body,
    );
  }
}

class OrderScreen extends StatefulWidget {
  const OrderScreen({
    super.key,
    required this.orderId,
    this.justPlaced = false,
  });

  final int orderId;
  final bool justPlaced;

  @override
  State<OrderScreen> createState() => _OrderScreenState();
}

class _OrderScreenState extends State<OrderScreen> {
  Order? _order;
  ApiException? _error;
  String? _cancelKey;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _load();
    if (widget.justPlaced) {
      WidgetsBinding.instance.addPostFrameCallback(
        (_) => showMessage(context, 'Thank you! Your order has been placed.'),
      );
    }
  }

  Future<void> _load() async {
    try {
      final o = await context.read<OrdersProvider>().detail(widget.orderId);
      if (mounted) {
        setState(() {
          _order = o;
          _error = null;
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e);
    }
  }

  Future<void> _cancel() async {
    if (!await confirmDialog(
      context,
      'Cancel order',
      'Cancel this order? Paid amounts are refunded to your wallet.',
      confirm: 'Cancel order',
      destructive: true,
    )) {
      return;
    }
    if (!mounted) return;
    _cancelKey ??= ApiClient.newIdempotencyKey();
    setState(() => _busy = true);
    try {
      final o = await context.read<OrdersProvider>().cancel(
        widget.orderId,
        _cancelKey!,
      );
      if (mounted) setState(() => _order = o);
      if (mounted) showMessage(context, 'Order cancelled');
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, error: true);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final o = _order;
    Widget body;
    if (_error != null) {
      body = ErrorView(message: _error!.message, onRetry: _load);
    } else if (o == null) {
      body = const LoadingView();
    } else {
      final a = o.address;
      body = RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Wrap(
              spacing: 8,
              children: [
                StatusChip(o.orderStatus),
                StatusChip(o.paymentStatus),
              ],
            ),
            Text(
              'Placed ${formatDate(o.createdAt)} · ${humanize(o.paymentMethod)}',
            ),
            if (o.canUploadProof) ...[
              const SizedBox(height: 12),
              Card(
                color: Theme.of(context).colorScheme.secondaryContainer,
                child: Padding(
                  padding: const EdgeInsets.all(12),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Complete your payment',
                        style: TextStyle(fontWeight: FontWeight.bold),
                      ),
                      PaymentInstructions(o.paymentInstructions),
                      const SizedBox(height: 8),
                      FilledButton.icon(
                        icon: const Icon(Icons.upload_file),
                        label: Text(
                          o.paymentStatus == 'proof_uploaded'
                              ? 'Replace payment proof'
                              : 'Upload payment proof',
                        ),
                        onPressed: () async {
                          final updated = await Navigator.push<Order>(
                            context,
                            MaterialPageRoute(
                              builder: (_) => PaymentProofScreen(order: o),
                            ),
                          );
                          if (updated != null && mounted) {
                            setState(() => _order = updated);
                          }
                        },
                      ),
                    ],
                  ),
                ),
              ),
            ],
            const SizedBox(height: 16),
            Text('Items', style: Theme.of(context).textTheme.titleMedium),
            for (final i in o.items)
              ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text(i.name),
                subtitle: Text(
                  '${i.quantity} × ${inr(i.unitPrice)} · GST ${i.gstPercent}%',
                ),
                trailing: Text(inr(i.total)),
              ),
            const Divider(),
            AmountRow('Items (incl. GST)', o.subtotal),
            AmountRow('  Taxable value', o.taxable),
            if (double.tryParse(o.igst) != 0)
              AmountRow('  IGST', o.igst)
            else ...[
              AmountRow('  CGST', o.cgst),
              AmountRow('  SGST', o.sgst),
            ],
            AmountRow('Shipping', o.shippingCost),
            AmountRow('Total', o.finalAmount, bold: true),
            const SizedBox(height: 16),
            Text(
              'Delivery address',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            Text(
              '${J.str(a, 'name')}, ${J.str(a, 'phone')}\n${J.str(a, 'address_line1')} ${J.str(a, 'address_line2')}\n${J.str(a, 'city')}, ${J.str(a, 'state')} — ${J.str(a, 'pincode')}',
            ),
            if (o.trackingNumber != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  'Courier: ${o.courierName ?? '—'} · Tracking: ${o.trackingNumber}',
                ),
              ),
            if (o.invoiceNumber != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text('${o.documentType}: ${o.invoiceNumber}'),
              ),
            const SizedBox(height: 16),
            Text('History', style: Theme.of(context).textTheme.titleMedium),
            for (final h in o.history)
              ListTile(
                dense: true,
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.circle, size: 10),
                title: Text('${humanize(h.type)}: ${humanize(h.to)}'),
                subtitle: Text(
                  [
                    formatDate(h.at),
                    h.note,
                  ].whereType<String>().where((s) => s.isNotEmpty).join(' · '),
                ),
              ),
            if (o.canCancel) ...[
              const SizedBox(height: 16),
              OutlinedButton.icon(
                onPressed: _busy ? null : _cancel,
                icon: const Icon(Icons.cancel_outlined),
                label: const Text('Cancel order'),
                style: OutlinedButton.styleFrom(
                  foregroundColor: Theme.of(context).colorScheme.error,
                ),
              ),
            ],
          ],
        ),
      );
    }
    return Scaffold(
      appBar: AppBar(title: Text(o?.number ?? 'Order')),
      body: body,
    );
  }
}

class PaymentInstructions extends StatelessWidget {
  const PaymentInstructions(this.data, {super.key});

  final Map<String, dynamic> data;

  @override
  Widget build(BuildContext context) {
    final upi = J.map(data['upi']);
    final bank = J.map(data['bank_transfer']);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (upi.isNotEmpty)
          SelectableText(
            'UPI ID: ${J.str(upi, 'upi_id')}${J.strOrNull(upi, 'upi_number') != null ? '  ·  UPI no: ${J.str(upi, 'upi_number')}' : ''}',
          ),
        if (bank.isNotEmpty)
          SelectableText(
            'Bank: ${J.str(bank, 'bank_name')}\nA/c name: ${J.str(bank, 'account_name')}\nA/c no: ${J.str(bank, 'account_number')}\nIFSC: ${J.str(bank, 'ifsc')}',
          ),
      ],
    );
  }
}

/// Picks an image and uploads it as payment proof (JPEG/PNG/WebP, ≤ 5 MB — validated again by the server).
Future<File?> pickProofImage(BuildContext context) async {
  final x = await ImagePicker().pickImage(
    source: ImageSource.gallery,
    imageQuality: 85,
    maxWidth: 2000,
  );
  if (x == null) return null;
  final f = File(x.path);
  if (await f.length() > 5 * 1024 * 1024) {
    if (context.mounted) {
      showMessage(context, 'The image must be 5 MB or smaller.', error: true);
    }
    return null;
  }
  return f;
}

class PaymentProofScreen extends StatefulWidget {
  const PaymentProofScreen({super.key, required this.order});

  final Order order;

  @override
  State<PaymentProofScreen> createState() => _PaymentProofScreenState();
}

class _PaymentProofScreenState extends State<PaymentProofScreen> {
  File? _file;
  final _ref = TextEditingController();
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _ref.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    if (_file == null) {
      setState(() => _error = 'Choose a screenshot of your payment.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final o = await context.read<OrdersProvider>().uploadProof(
        widget.order.id,
        _file!,
        _ref.text.trim(),
      );
      if (mounted) Navigator.pop(context, o);
    } on ApiException catch (e) {
      if (mounted) {
        setState(
          () => _error =
              e.fieldErrors['file'] ??
              e.fieldErrors['bank_reference'] ??
              e.message,
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Payment proof')),
    body: ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          'Order ${widget.order.number} · Pay ${inr(widget.order.finalAmount)}',
        ),
        const SizedBox(height: 8),
        PaymentInstructions(widget.order.paymentInstructions),
        const SizedBox(height: 16),
        if (_file != null)
          ClipRRect(
            borderRadius: BorderRadius.circular(8),
            child: Image.file(_file!, height: 220, fit: BoxFit.contain),
          ),
        OutlinedButton.icon(
          icon: const Icon(Icons.image_outlined),
          label: Text(
            _file == null ? 'Choose screenshot' : 'Choose a different image',
          ),
          onPressed: () async {
            final f = await pickProofImage(context);
            if (f != null && mounted) setState(() => _file = f);
          },
        ),
        const SizedBox(height: 12),
        TextField(
          controller: _ref,
          maxLength: 150,
          decoration: const InputDecoration(
            labelText: 'UTR / reference (optional)',
          ),
        ),
        if (_error != null)
          Text(
            _error!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          ),
        const SizedBox(height: 12),
        FilledButton(
          onPressed: _busy ? null : _submit,
          child: _busy
              ? const SizedBox(
                  height: 20,
                  width: 20,
                  child: CircularProgressIndicator(strokeWidth: 2),
                )
              : const Text('Upload proof'),
        ),
      ],
    ),
  );
}
