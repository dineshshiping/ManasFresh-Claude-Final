import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import 'config/app_config.dart';
import 'core/api_client.dart';
import 'core/manasfresh_api.dart';
import 'core/token_store.dart';
import 'providers/auth_provider.dart';
import 'providers/data_providers.dart';
import 'screens/account_screens.dart';
import 'screens/cart_screens.dart';
import 'screens/catalog_screens.dart';
import 'screens/order_screens.dart';
import 'screens/system_screens.dart';

class ManasFreshApp extends StatelessWidget {
  const ManasFreshApp({super.key, this.api, this.tokens});

  /// Injectable for tests.
  final ManasFreshApi? api;
  final TokenStore? tokens;

  @override
  Widget build(BuildContext context) {
    final store = tokens ?? SecureTokenStore();
    final mfApi =
        api ??
        ManasFreshApi(ApiClient(baseUrl: AppConfig.baseUrl, tokens: store));
    return MultiProvider(
      providers: [
        Provider<ManasFreshApi>.value(value: mfApi),
        ChangeNotifierProvider(create: (_) => SettingsProvider(mfApi)..load()),
        ChangeNotifierProvider(
          create: (_) => AuthProvider(mfApi, store)..bootstrap(),
        ),
        ChangeNotifierProvider(create: (_) => CatalogProvider(mfApi)),
        ChangeNotifierProvider(create: (_) => CartProvider(mfApi)),
        ChangeNotifierProvider(create: (_) => AddressProvider(mfApi)),
        ChangeNotifierProvider(create: (_) => OrdersProvider(mfApi)),
        ChangeNotifierProvider(create: (_) => WalletProvider(mfApi)),
        ChangeNotifierProvider(create: (_) => ContentProvider(mfApi)),
      ],
      child: MaterialApp(
        title: 'ManasFresh',
        debugShowCheckedModeBanner: false,
        theme: ThemeData(
          colorScheme: ColorScheme.fromSeed(seedColor: const Color(0xFF2F7D32)),
          useMaterial3: true,
          inputDecorationTheme: const InputDecorationTheme(
            border: OutlineInputBorder(),
          ),
        ),
        home: const RootGate(),
      ),
    );
  }
}

/// Shows splash until settings/auth are ready, the maintenance screen when the store is closed,
/// otherwise the main tab shell.
class RootGate extends StatelessWidget {
  const RootGate({super.key});

  @override
  Widget build(BuildContext context) {
    final settings = context.watch<SettingsProvider>();
    final auth = context.watch<AuthProvider>();
    if (settings.maintenance) return const MaintenanceScreen();
    if (settings.settings == null || !auth.initialized) {
      if (settings.error != null) {
        return Scaffold(
          body: ErrorScreenBody(
            message: settings.error!.message,
            onRetry: settings.load,
          ),
        );
      }
      return const SplashScreen();
    }
    return const MainShell();
  }
}

class MainShell extends StatefulWidget {
  const MainShell({super.key});

  @override
  State<MainShell> createState() => _MainShellState();
}

class _MainShellState extends State<MainShell> {
  int _index = 0;

  static const _pages = [
    HomeScreen(),
    ProductsScreen(),
    CartScreen(),
    OrdersScreen(),
    AccountScreen(),
  ];

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (context.read<AuthProvider>().isSignedIn) {
        context.read<CartProvider>().load();
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final count = context.select<CartProvider, int>((c) => c.count);
    return Scaffold(
      body: IndexedStack(index: _index, children: _pages),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _index,
        onDestinationSelected: (i) => setState(() => _index = i),
        destinations: [
          const NavigationDestination(
            icon: Icon(Icons.home_outlined),
            selectedIcon: Icon(Icons.home),
            label: 'Home',
          ),
          const NavigationDestination(
            icon: Icon(Icons.storefront_outlined),
            selectedIcon: Icon(Icons.storefront),
            label: 'Shop',
          ),
          NavigationDestination(
            icon: Badge(
              isLabelVisible: count > 0,
              label: Text('$count'),
              child: const Icon(Icons.shopping_basket_outlined),
            ),
            selectedIcon: const Icon(Icons.shopping_basket),
            label: 'Cart',
          ),
          const NavigationDestination(
            icon: Icon(Icons.receipt_long_outlined),
            selectedIcon: Icon(Icons.receipt_long),
            label: 'Orders',
          ),
          const NavigationDestination(
            icon: Icon(Icons.person_outline),
            selectedIcon: Icon(Icons.person),
            label: 'Account',
          ),
        ],
      ),
    );
  }
}

/// Shown when the build-time configuration is invalid (e.g. http API URL in release).
class ConfigErrorApp extends StatelessWidget {
  const ConfigErrorApp({super.key, required this.message});

  final String message;

  @override
  Widget build(BuildContext context) => MaterialApp(
    debugShowCheckedModeBanner: false,
    home: Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              const Icon(Icons.settings_suggest_outlined, size: 56),
              const SizedBox(height: 12),
              const Text(
                'App configuration error',
                style: TextStyle(fontSize: 20, fontWeight: FontWeight.bold),
              ),
              const SizedBox(height: 8),
              Text(message, textAlign: TextAlign.center),
            ],
          ),
        ),
      ),
    ),
  );
}
