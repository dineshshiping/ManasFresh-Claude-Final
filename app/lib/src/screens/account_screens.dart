import 'dart:async';
import 'dart:io';

import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../core/api_exception.dart';
import '../core/manasfresh_api.dart';
import '../models/json.dart';
import '../models/models.dart';
import '../providers/auth_provider.dart';
import '../providers/base.dart';
import '../providers/data_providers.dart';
import '../widgets/common.dart';
import 'order_screens.dart';

// ---------------------------------------------------------------- Login / OTP

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _phone = TextEditingController();
  final _otp = TextEditingController();
  bool _codeSent = false;
  bool _busy = false;
  String? _error;
  int _cooldown = 0;
  Timer? _timer;

  @override
  void dispose() {
    _phone.dispose();
    _otp.dispose();
    _timer?.cancel();
    super.dispose();
  }

  String get _otpMode =>
      context.read<SettingsProvider>().settings?.otpMode ?? 'disabled';

  void _startCooldown(int seconds) {
    _timer?.cancel();
    setState(() => _cooldown = seconds);
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      setState(() => _cooldown = _cooldown > 0 ? _cooldown - 1 : 0);
      if (_cooldown == 0) t.cancel();
    });
  }

  Future<void> _send() async {
    final phone = AuthProvider.normalizePhone(_phone.text);
    if (phone == null) {
      setState(() => _error = 'Enter a valid 10-digit mobile number.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final wait = await context.read<AuthProvider>().sendOtp(
        phone,
        otpMode: _otpMode,
      );
      setState(() => _codeSent = true);
      _startCooldown(wait);
    } on ApiException catch (e) {
      setState(() => _error = e.fieldErrors['phone'] ?? e.message);
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _verify() async {
    final otp = _otp.text.trim();
    if (!RegExp(r'^\d{6}$').hasMatch(otp)) {
      setState(() => _error = 'Enter the 6-digit code.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final auth = context.read<AuthProvider>();
      await auth.verifyOtp(otp, otpMode: _otpMode);
      if (!mounted) return;
      context.read<CartProvider>().load();
      context.read<OrdersProvider>().load();
      if (auth.user?.profileComplete == false) {
        await Navigator.push(
          context,
          MaterialPageRoute(
            builder: (_) => const ProfileScreen(completing: true),
          ),
        );
      }
      if (mounted) Navigator.pop(context, true);
    } on ApiException catch (e) {
      setState(() => _error = e.message);
    } catch (e) {
      setState(() => _error = errorText(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final mode =
        context.watch<SettingsProvider>().settings?.otpMode ?? 'disabled';
    return Scaffold(
      appBar: AppBar(title: const Text('Sign in')),
      body: ListView(
        padding: const EdgeInsets.all(24),
        children: [
          Text(
            'Sign in with your mobile number',
            style: Theme.of(context).textTheme.titleLarge,
          ),
          const SizedBox(height: 8),
          const Text(
            "We'll send you a one-time password. New here? An account is created automatically.",
          ),
          const SizedBox(height: 24),
          if (mode == 'disabled')
            const Text('Sign-in is temporarily unavailable.')
          else if (!_codeSent) ...[
            TextField(
              controller: _phone,
              keyboardType: TextInputType.phone,
              autofillHints: const [AutofillHints.telephoneNumber],
              maxLength: 16,
              decoration: const InputDecoration(
                labelText: 'Mobile number',
                prefixText: '+91 ',
                counterText: '',
              ),
              onSubmitted: (_) => _send(),
            ),
            const SizedBox(height: 16),
            FilledButton(
              onPressed: _busy ? null : _send,
              child: const Text('Send OTP'),
            ),
          ] else ...[
            Text(
              'Code sent to ${context.read<AuthProvider>().pendingPhone ?? ''}',
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _otp,
              keyboardType: TextInputType.number,
              autofillHints: const [AutofillHints.oneTimeCode],
              maxLength: 6,
              textAlign: TextAlign.center,
              style: const TextStyle(fontSize: 24, letterSpacing: 8),
              decoration: const InputDecoration(
                labelText: 'One-time password',
                counterText: '',
              ),
              onSubmitted: (_) => _verify(),
            ),
            const SizedBox(height: 16),
            FilledButton(
              onPressed: _busy ? null : _verify,
              child: const Text('Verify & continue'),
            ),
            TextButton(
              onPressed: (_busy || _cooldown > 0) ? null : _send,
              child: Text(
                _cooldown > 0 ? 'Resend in ${_cooldown}s' : 'Resend OTP',
              ),
            ),
            TextButton(
              onPressed: () => setState(() => _codeSent = false),
              child: const Text('Change number'),
            ),
          ],
          if (_busy)
            const Padding(
              padding: EdgeInsets.only(top: 12),
              child: LinearProgressIndicator(),
            ),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
                semanticsLabel: 'Error: $_error',
              ),
            ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------- Account hub

class AccountScreen extends StatelessWidget {
  const AccountScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final auth = context.watch<AuthProvider>();
    final user = auth.user;
    void open(Widget w) =>
        Navigator.push(context, MaterialPageRoute(builder: (_) => w));
    return Scaffold(
      appBar: AppBar(title: const Text('Account')),
      body: ListView(
        children: [
          if (user == null)
            ListTile(
              leading: const Icon(Icons.login),
              title: const Text('Sign in or create account'),
              onTap: () => Navigator.push(
                context,
                MaterialPageRoute(builder: (_) => const LoginScreen()),
              ),
            )
          else ...[
            ListTile(
              leading: const CircleAvatar(child: Icon(Icons.person)),
              title: Text(user.name ?? 'Complete your profile'),
              subtitle: Text(user.phone),
              onTap: () => open(const ProfileScreen()),
            ),
            ListTile(
              leading: const Icon(Icons.account_balance_wallet_outlined),
              title: const Text('Wallet'),
              subtitle: Text(inr(user.walletBalance)),
              onTap: () => open(const WalletScreen()),
            ),
            ListTile(
              leading: const Icon(Icons.location_on_outlined),
              title: const Text('Addresses'),
              onTap: () => open(const AddressesScreen()),
            ),
            ListTile(
              leading: const Icon(Icons.phone_iphone),
              title: const Text('Change phone number'),
              onTap: () => open(const ChangePhoneScreen()),
            ),
          ],
          const Divider(),
          ListTile(
            leading: const Icon(Icons.article_outlined),
            title: const Text('Blog'),
            onTap: () => open(const BlogListScreen()),
          ),
          ListTile(
            leading: const Icon(Icons.info_outline),
            title: const Text('About us'),
            onTap: () => open(const AboutScreen()),
          ),
          if (user != null) ...[
            const Divider(),
            ListTile(
              leading: const Icon(Icons.logout),
              title: const Text('Sign out'),
              onTap: () async {
                if (!await confirmDialog(
                  context,
                  'Sign out',
                  'Sign out of this device?',
                  confirm: 'Sign out',
                )) {
                  return;
                }
                if (!context.mounted) return;
                await context.read<AuthProvider>().logout();
                if (context.mounted) context.read<CartProvider>().reset();
              },
            ),
            ListTile(
              leading: Icon(
                Icons.devices_other,
                color: Theme.of(context).colorScheme.error,
              ),
              title: const Text('Sign out of all devices'),
              onTap: () => open(const LogoutAllScreen()),
            ),
          ],
        ],
      ),
    );
  }
}

class ProfileScreen extends StatefulWidget {
  const ProfileScreen({super.key, this.completing = false});

  final bool completing;

  @override
  State<ProfileScreen> createState() => _ProfileScreenState();
}

class _ProfileScreenState extends State<ProfileScreen> {
  final _form = GlobalKey<FormState>();
  late final TextEditingController _name;
  late final TextEditingController _email;
  Map<String, String> _errors = {};
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    final u = context.read<AuthProvider>().user;
    _name = TextEditingController(text: u?.name ?? '');
    _email = TextEditingController(text: u?.email ?? '');
  }

  @override
  void dispose() {
    _name.dispose();
    _email.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() {
      _busy = true;
      _errors = {};
    });
    try {
      final u = await context.read<ManasFreshApi>().updateProfile(
        name: _name.text.trim(),
        email: _email.text.trim(),
      );
      if (!mounted) return;
      context.read<AuthProvider>().setUser(u);
      showMessage(context, 'Profile saved');
      Navigator.pop(context);
    } on ApiException catch (e) {
      setState(() => _errors = e.fieldErrors);
      if (e.fieldErrors.isEmpty && mounted) {
        showMessage(context, e.message, error: true);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(widget.completing ? 'Complete your profile' : 'Profile'),
    ),
    body: Form(
      key: _form,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          TextFormField(
            controller: _name,
            autofillHints: const [AutofillHints.name],
            decoration: InputDecoration(
              labelText: 'Full name',
              errorText: _errors['name'],
            ),
            validator: (v) =>
                (v == null || v.trim().length < 2) ? 'Enter your name' : null,
          ),
          const SizedBox(height: 12),
          TextFormField(
            controller: _email,
            keyboardType: TextInputType.emailAddress,
            autofillHints: const [AutofillHints.email],
            decoration: InputDecoration(
              labelText: 'Email (optional)',
              errorText: _errors['email'],
            ),
            validator: (v) =>
                (v != null &&
                    v.isNotEmpty &&
                    !RegExp(r'^[^@\s]+@[^@\s]+\.[^@\s]+$').hasMatch(v))
                ? 'Enter a valid email'
                : null,
          ),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: _busy ? null : _save,
            child: const Text('Save'),
          ),
          if (widget.completing)
            TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('Skip for now'),
            ),
        ],
      ),
    ),
  );
}

class ChangePhoneScreen extends StatefulWidget {
  const ChangePhoneScreen({super.key});

  @override
  State<ChangePhoneScreen> createState() => _ChangePhoneScreenState();
}

class _ChangePhoneScreenState extends State<ChangePhoneScreen> {
  final _phone = TextEditingController();
  final _otp = TextEditingController();
  String? _challenge;
  String? _normalized;
  String? _error;
  bool _busy = false;

  @override
  void dispose() {
    _phone.dispose();
    _otp.dispose();
    super.dispose();
  }

  Future<void> _run(Future<void> Function() f) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await f();
    } on ApiException catch (e) {
      setState(() => _error = e.fieldErrors['phone'] ?? e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final firebase =
        context.watch<SettingsProvider>().settings?.otpMode == 'firebase';
    return Scaffold(
      appBar: AppBar(title: const Text('Change phone number')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          const Text(
            'After the change you will be signed out on every other device.',
          ),
          const SizedBox(height: 16),
          if (firebase)
            const Text(
              'Phone changes with Firebase sign-in are available on the website (Account → Change phone).',
            )
          else if (_challenge == null) ...[
            TextField(
              controller: _phone,
              keyboardType: TextInputType.phone,
              decoration: const InputDecoration(
                labelText: 'New mobile number',
                prefixText: '+91 ',
              ),
            ),
            const SizedBox(height: 12),
            FilledButton(
              onPressed: _busy
                  ? null
                  : () => _run(() async {
                      _normalized = AuthProvider.normalizePhone(_phone.text);
                      if (_normalized == null) {
                        throw ApiException(
                          status: 422,
                          code: 'VALIDATION_ERROR',
                          message: 'Enter a valid mobile number.',
                        );
                      }
                      final r = await context.read<ManasFreshApi>().requestOtp(
                        _normalized!,
                        purpose: 'change_phone',
                      );
                      setState(() => _challenge = J.str(r, 'challenge_id'));
                    }),
              child: const Text('Send OTP'),
            ),
          ] else ...[
            Text('Code sent to $_normalized'),
            TextField(
              controller: _otp,
              keyboardType: TextInputType.number,
              maxLength: 6,
              decoration: const InputDecoration(labelText: 'OTP'),
            ),
            FilledButton(
              onPressed: _busy
                  ? null
                  : () => _run(() async {
                      await context.read<AuthProvider>().changePhone(
                        _challenge!,
                        _normalized!,
                        _otp.text.trim(),
                      );
                      if (!context.mounted) return;
                      showMessage(context, 'Phone number updated');
                      Navigator.pop(context);
                    }),
              child: const Text('Verify & change'),
            ),
          ],
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            ),
        ],
      ),
    );
  }
}

class LogoutAllScreen extends StatefulWidget {
  const LogoutAllScreen({super.key});

  @override
  State<LogoutAllScreen> createState() => _LogoutAllScreenState();
}

class _LogoutAllScreenState extends State<LogoutAllScreen> {
  final _otp = TextEditingController();
  String? _challenge;
  String? _error;

  @override
  void dispose() {
    _otp.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final phone = context.read<AuthProvider>().user?.phone ?? '';
    return Scaffold(
      appBar: AppBar(title: const Text('Sign out everywhere')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Text(
            'For your security we need to verify $phone before signing out all devices.',
          ),
          const SizedBox(height: 16),
          if (_challenge == null)
            FilledButton(
              onPressed: () async {
                try {
                  final r = await context.read<ManasFreshApi>().requestOtp(
                    phone,
                  );
                  setState(() => _challenge = J.str(r, 'challenge_id'));
                } on ApiException catch (e) {
                  setState(() => _error = e.message);
                }
              },
              child: const Text('Send OTP'),
            )
          else ...[
            TextField(
              controller: _otp,
              keyboardType: TextInputType.number,
              maxLength: 6,
              decoration: const InputDecoration(labelText: 'OTP'),
            ),
            FilledButton(
              style: FilledButton.styleFrom(
                backgroundColor: Theme.of(context).colorScheme.error,
              ),
              onPressed: () async {
                try {
                  await context.read<AuthProvider>().logoutAll(
                    _challenge!,
                    _otp.text.trim(),
                  );
                  if (!context.mounted) return;
                  context.read<CartProvider>().reset();
                  Navigator.pop(context);
                } on ApiException catch (e) {
                  setState(() => _error = e.message);
                }
              },
              child: const Text('Sign out of all devices'),
            ),
          ],
          if (_error != null)
            Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
        ],
      ),
    );
  }
}

// ---------------------------------------------------------------- Addresses

class AddressesScreen extends StatefulWidget {
  const AddressesScreen({super.key});

  @override
  State<AddressesScreen> createState() => _AddressesScreenState();
}

class _AddressesScreenState extends State<AddressesScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => context.read<AddressProvider>().load(),
    );
  }

  @override
  Widget build(BuildContext context) {
    final p = context.watch<AddressProvider>();
    Widget body;
    if (p.status == LoadStatus.error && p.items.isEmpty) {
      body = ErrorView(message: p.error!.message, onRetry: p.load);
    } else if (p.isLoading && p.items.isEmpty) {
      body = const LoadingView();
    } else if (p.items.isEmpty) {
      body = const EmptyView(
        icon: Icons.location_off_outlined,
        message: 'No saved addresses yet.',
      );
    } else {
      body = ListView(
        children: [
          for (final a in p.items)
            ListTile(
              title: Text(a.name + (a.isDefault ? '  (default)' : '')),
              subtitle: Text('${a.phone}\n${a.oneLine}'),
              isThreeLine: true,
              onTap: () => Navigator.push(
                context,
                MaterialPageRoute(
                  builder: (_) => AddressFormScreen(address: a),
                ),
              ),
              trailing: IconButton(
                tooltip: 'Delete address',
                icon: const Icon(Icons.delete_outline),
                onPressed: () async {
                  if (!await confirmDialog(
                    context,
                    'Delete address',
                    'Delete this address?',
                    confirm: 'Delete',
                    destructive: true,
                  )) {
                    return;
                  }
                  try {
                    await p.delete(a.id);
                  } on ApiException catch (e) {
                    if (context.mounted) {
                      showMessage(context, e.message, error: true);
                    }
                  }
                },
              ),
            ),
        ],
      );
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Addresses')),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => Navigator.push(
          context,
          MaterialPageRoute(builder: (_) => const AddressFormScreen()),
        ),
        icon: const Icon(Icons.add),
        label: const Text('Add address'),
      ),
      body: body,
    );
  }
}

class AddressFormScreen extends StatefulWidget {
  const AddressFormScreen({super.key, this.address});

  final Address? address;

  @override
  State<AddressFormScreen> createState() => _AddressFormScreenState();
}

class _AddressFormScreenState extends State<AddressFormScreen> {
  final _form = GlobalKey<FormState>();
  final Map<String, TextEditingController> _c = {};
  String _type = 'home';
  bool _default = false;
  Map<String, String> _errors = {};
  bool _busy = false;

  static const _fields = {
    'name': 'Full name',
    'phone': 'Mobile number',
    'address_line1': 'Address line 1',
    'address_line2': 'Address line 2 (optional)',
    'landmark': 'Landmark (optional)',
    'city': 'City',
    'state': 'State',
    'pincode': 'Pincode',
  };

  @override
  void initState() {
    super.initState();
    final a = widget.address;
    final values = a == null ? <String, dynamic>{} : a.toJson();
    for (final k in _fields.keys) {
      _c[k] = TextEditingController(text: (values[k] ?? '').toString());
    }
    _type = a?.type ?? 'home';
    _default = a?.isDefault ?? false;
  }

  @override
  void dispose() {
    for (final c in _c.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    if (!_form.currentState!.validate()) return;
    setState(() {
      _busy = true;
      _errors = {};
    });
    final body = <String, dynamic>{
      for (final e in _c.entries)
        e.key: e.value.text.trim().isEmpty ? null : e.value.text.trim(),
      'address_type': _type,
      'is_default': _default,
    };
    try {
      await context.read<AddressProvider>().save(widget.address?.id, body);
      if (mounted) Navigator.pop(context);
    } on ApiException catch (e) {
      setState(() => _errors = e.fieldErrors);
      if (e.fieldErrors.isEmpty && mounted) {
        showMessage(context, e.message, error: true);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(widget.address == null ? 'Add address' : 'Edit address'),
    ),
    body: Form(
      key: _form,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          for (final e in _fields.entries) ...[
            TextFormField(
              controller: _c[e.key],
              keyboardType: e.key == 'phone'
                  ? TextInputType.phone
                  : (e.key == 'pincode'
                        ? TextInputType.number
                        : TextInputType.text),
              maxLength: e.key == 'pincode' ? 6 : null,
              decoration: InputDecoration(
                labelText: e.value,
                errorText: _errors[e.key],
                counterText: '',
              ),
              validator: (v) {
                final t = v?.trim() ?? '';
                if (e.value.contains('optional')) return null;
                if (t.isEmpty) return '${e.value} is required';
                if (e.key == 'pincode' &&
                    !RegExp(r'^[1-9]\d{5}$').hasMatch(t)) {
                  return 'Enter a valid 6-digit pincode';
                }
                return null;
              },
            ),
            const SizedBox(height: 12),
          ],
          DropdownButtonFormField<String>(
            initialValue: _type,
            decoration: const InputDecoration(labelText: 'Address type'),
            items: const [
              DropdownMenuItem(value: 'home', child: Text('Home')),
              DropdownMenuItem(value: 'office', child: Text('Office')),
              DropdownMenuItem(value: 'other', child: Text('Other')),
            ],
            onChanged: (v) => setState(() => _type = v ?? 'home'),
          ),
          SwitchListTile(
            value: _default,
            onChanged: (v) => setState(() => _default = v),
            title: const Text('Default address'),
          ),
          FilledButton(
            onPressed: _busy ? null : _save,
            child: const Text('Save address'),
          ),
        ],
      ),
    ),
  );
}

// ---------------------------------------------------------------- Wallet

class WalletScreen extends StatefulWidget {
  const WalletScreen({super.key});

  @override
  State<WalletScreen> createState() => _WalletScreenState();
}

class _WalletScreenState extends State<WalletScreen> {
  final _amount = TextEditingController();
  final _note = TextEditingController();
  File? _file;
  String? _error;
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => context.read<WalletProvider>().load(),
    );
  }

  @override
  void dispose() {
    _amount.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final amt = _amount.text.trim();
    if (!RegExp(r'^\d{1,8}(\.\d{1,2})?$').hasMatch(amt)) {
      setState(() => _error = 'Enter a valid amount.');
      return;
    }
    if (_file == null) {
      setState(() => _error = 'Choose a payment screenshot.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await context.read<WalletProvider>().requestRecharge(
        amt,
        _file!,
        note: _note.text.trim(),
      );
      if (!mounted) return;
      _amount.clear();
      _note.clear();
      setState(() => _file = null);
      showMessage(context, 'Recharge request submitted for review');
    } on ApiException catch (e) {
      setState(
        () => _error =
            e.fieldErrors['amount'] ?? e.fieldErrors['file'] ?? e.message,
      );
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final w = context.watch<WalletProvider>();
    final s = w.summary;
    Widget body;
    if (s == null && w.status == LoadStatus.error) {
      body = ErrorView(message: w.error!.message, onRetry: w.load);
    } else if (s == null) {
      body = const LoadingView();
    } else {
      body = RefreshIndicator(
        onRefresh: w.load,
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Card(
              color: Theme.of(context).colorScheme.primaryContainer,
              child: Padding(
                padding: const EdgeInsets.all(16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Text('Available balance'),
                    Text(
                      inr(s.balance),
                      style: Theme.of(context).textTheme.headlineMedium,
                    ),
                  ],
                ),
              ),
            ),
            if (s.enabled) ...[
              const SizedBox(height: 16),
              Text('Add money', style: Theme.of(context).textTheme.titleMedium),
              Text(
                'Pay ${inr(s.minAddition)}–${inr(s.maxAddition)} by UPI/bank transfer, then upload the screenshot.',
              ),
              PaymentInstructions(s.instructions),
              const SizedBox(height: 8),
              TextField(
                controller: _amount,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: const InputDecoration(labelText: 'Amount (₹)'),
                onChanged: (_) =>
                    context.read<WalletProvider>().discardPending(),
              ),
              const SizedBox(height: 8),
              TextField(
                controller: _note,
                maxLength: 255,
                decoration: const InputDecoration(
                  labelText: 'Reference (optional)',
                ),
              ),
              OutlinedButton.icon(
                icon: const Icon(Icons.image_outlined),
                label: Text(
                  _file == null ? 'Choose screenshot' : 'Screenshot selected',
                ),
                onPressed: () async {
                  final f = await pickProofImage(context);
                  if (f != null && context.mounted) {
                    context.read<WalletProvider>().discardPending();
                    setState(() => _file = f);
                  }
                },
              ),
              if (_error != null)
                Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              FilledButton(
                onPressed: _busy ? null : _submit,
                child: const Text('Submit recharge request'),
              ),
            ],
            const SizedBox(height: 24),
            Text(
              'Recent requests',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (s.requests.isEmpty) const Text('No requests yet.'),
            for (final r in s.requests)
              ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text(inr(r.amount)),
                subtitle: Text(
                  [
                    formatDate(r.createdAt),
                    r.note,
                  ].whereType<String>().join(' · '),
                ),
                trailing: StatusChip(r.status),
              ),
            const SizedBox(height: 16),
            Text(
              'Transactions',
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (s.transactions.isEmpty) const Text('No transactions yet.'),
            for (final t in s.transactions)
              ListTile(
                contentPadding: EdgeInsets.zero,
                title: Text(t.description),
                subtitle: Text(
                  '${formatDate(t.createdAt)} · balance ${inr(t.balanceAfter)}',
                ),
                trailing: Text(
                  '${t.type == 'credit' ? '+' : '−'}${inr(t.amount)}',
                  style: TextStyle(
                    color: t.type == 'credit'
                        ? Colors.green.shade700
                        : Theme.of(context).colorScheme.error,
                  ),
                ),
              ),
          ],
        ),
      );
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Wallet')),
      body: body,
    );
  }
}

// ---------------------------------------------------------------- Content

class BlogListScreen extends StatefulWidget {
  const BlogListScreen({super.key});

  @override
  State<BlogListScreen> createState() => _BlogListScreenState();
}

class _BlogListScreenState extends State<BlogListScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => context.read<ContentProvider>().loadBlogs(),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.watch<ContentProvider>();
    Widget body;
    if (c.status == LoadStatus.error && c.posts.isEmpty) {
      body = ErrorView(message: c.error!.message, onRetry: c.loadBlogs);
    } else if (c.isLoading && c.posts.isEmpty) {
      body = const LoadingView();
    } else if (c.posts.isEmpty) {
      body = const EmptyView(
        icon: Icons.article_outlined,
        message: 'No articles yet.',
      );
    } else {
      body = ListView(
        children: [
          for (final p in c.posts)
            ListTile(
              leading: SizedBox(
                width: 64,
                height: 48,
                child: NetImage(p.imageUrl),
              ),
              title: Text(p.title),
              subtitle: Text(
                p.excerpt,
                maxLines: 2,
                overflow: TextOverflow.ellipsis,
              ),
              onTap: () => Navigator.push(
                context,
                MaterialPageRoute(builder: (_) => BlogScreen(id: p.id)),
              ),
            ),
        ],
      );
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Blog')),
      body: body,
    );
  }
}

class BlogScreen extends StatelessWidget {
  const BlogScreen({super.key, required this.id});

  final int id;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Article')),
    body: FutureBuilder<BlogPost>(
      future: context.read<ContentProvider>().post(id),
      builder: (ctx, snap) {
        if (snap.hasError) {
          return ErrorView(
            message: errorText(snap.error!),
            onRetry: () => Navigator.pushReplacement(
              context,
              MaterialPageRoute(builder: (_) => BlogScreen(id: id)),
            ),
          );
        }
        if (!snap.hasData) return const LoadingView();
        final p = snap.data!;
        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(p.title, style: Theme.of(context).textTheme.headlineSmall),
            Text(
              formatDate(p.publishedAt),
              style: Theme.of(context).textTheme.bodySmall,
            ),
            if (p.imageUrl != null)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 12),
                child: NetImage(p.imageUrl),
              ),
            Text(htmlToText(p.contentHtml)),
          ],
        );
      },
    ),
  );
}

class AboutScreen extends StatefulWidget {
  const AboutScreen({super.key});

  @override
  State<AboutScreen> createState() => _AboutScreenState();
}

class _AboutScreenState extends State<AboutScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => context.read<ContentProvider>().loadAbout(),
    );
  }

  @override
  Widget build(BuildContext context) {
    final c = context.watch<ContentProvider>();
    final a = c.about;
    return Scaffold(
      appBar: AppBar(title: const Text('About us')),
      body: a == null
          ? (c.status == LoadStatus.error
                ? ErrorView(message: c.error!.message, onRetry: c.loadAbout)
                : const LoadingView())
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  J.str(a, 'title'),
                  style: Theme.of(context).textTheme.headlineSmall,
                ),
                const SizedBox(height: 12),
                Text(htmlToText(J.strOrNull(a, 'content_html'))),
                const SizedBox(height: 16),
                if (J.strOrNull(a, 'site_email') != null)
                  SelectableText('Email: ${J.str(a, 'site_email')}'),
                if (J.strOrNull(a, 'site_phone') != null)
                  SelectableText('Phone: ${J.str(a, 'site_phone')}'),
                if (J.strOrNull(a, 'site_address') != null)
                  SelectableText(J.str(a, 'site_address')),
              ],
            ),
    );
  }
}
