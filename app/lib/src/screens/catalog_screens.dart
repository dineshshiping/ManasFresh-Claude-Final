import 'package:material_ui/material_ui.dart';
import 'package:provider/provider.dart';

import '../core/api_exception.dart';
import '../core/manasfresh_api.dart';
import '../models/models.dart';
import '../providers/auth_provider.dart';
import '../providers/base.dart';
import '../providers/data_providers.dart';
import '../widgets/common.dart';
import 'account_screens.dart';

/// Ensures the customer is signed in, opening the login screen if needed. Returns true when signed in.
Future<bool> requireLogin(BuildContext context) async {
  if (context.read<AuthProvider>().isSignedIn) return true;
  final ok = await Navigator.of(context)
      .push<bool>(MaterialPageRoute(builder: (_) => const LoginScreen()));
  return ok == true;
}

Future<void> addToCartFlow(
  BuildContext context,
  Product p, {
  int qty = 1,
}) async {
  if (!await requireLogin(context)) return;
  if (!context.mounted) return;
  try {
    await context.read<CartProvider>().add(p.id, qty);
    if (context.mounted) showMessage(context, 'Added ${p.name} to cart');
  } on ApiException catch (e) {
    if (context.mounted) showMessage(context, e.message, error: true);
  }
}

class HomeScreen extends StatefulWidget {
  const HomeScreen({super.key});

  @override
  State<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends State<HomeScreen> {
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => context.read<CatalogProvider>().loadHome(),
    );
  }

  @override
  Widget build(BuildContext context) {
    final catalog = context.watch<CatalogProvider>();
    final settings = context.watch<SettingsProvider>().settings;
    final home = catalog.home;
    Widget body;
    if (home == null && catalog.status == LoadStatus.error) {
      body = ErrorView(
        message: catalog.error!.message,
        onRetry: catalog.loadHome,
      );
    } else if (home == null) {
      body = const LoadingView();
    } else {
      body = RefreshIndicator(
        onRefresh: catalog.loadHome,
        child: ListView(
          padding: const EdgeInsets.only(bottom: 24),
          children: [
            if (home.slides.isNotEmpty)
              SizedBox(
                height: 180,
                child: PageView(
                  children: [
                    for (final s in home.slides)
                      Stack(
                        fit: StackFit.expand,
                        children: [
                          NetImage(s.imageUrl),
                          Container(color: Colors.black38),
                          Padding(
                            padding: const EdgeInsets.all(16),
                            child: Column(
                              mainAxisAlignment: MainAxisAlignment.end,
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  s.title,
                                  style: const TextStyle(
                                    color: Colors.white,
                                    fontSize: 22,
                                    fontWeight: FontWeight.bold,
                                  ),
                                ),
                                if (s.subtitle != null)
                                  Text(
                                    s.subtitle!,
                                    style: const TextStyle(color: Colors.white),
                                  ),
                              ],
                            ),
                          ),
                        ],
                      ),
                  ],
                ),
              )
            else
              Container(
                padding: const EdgeInsets.all(24),
                color: Theme.of(context).colorScheme.primaryContainer,
                child: Text(
                  settings?.tagline.isNotEmpty == true
                      ? settings!.tagline
                      : 'Pure organic products',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
            _Section(title: 'Categories'),
            SizedBox(
              height: 96,
              child: home.categories.isEmpty
                  ? const Center(child: Text('Categories coming soon'))
                  : ListView.separated(
                      scrollDirection: Axis.horizontal,
                      padding: const EdgeInsets.symmetric(horizontal: 16),
                      itemCount: home.categories.length,
                      separatorBuilder: (_, _) => const SizedBox(width: 8),
                      itemBuilder: (ctx, i) {
                        final c = home.categories[i];
                        return ActionChip(
                          avatar: const Icon(Icons.eco),
                          label: Text('${c.name} (${c.productCount})'),
                          onPressed: () => Navigator.push(
                            ctx,
                            MaterialPageRoute(
                              builder: (_) => ProductsScreen(
                                categoryId: c.id,
                                title: c.name,
                              ),
                            ),
                          ),
                        );
                      },
                    ),
            ),
            _Section(title: 'Featured products'),
            if (home.featured.isEmpty)
              const Padding(
                padding: EdgeInsets.all(16),
                child: Text('No featured products yet.'),
              )
            else
              _ProductGrid(products: home.featured, shrinkWrap: true),
          ],
        ),
      );
    }
    return Scaffold(
      appBar: AppBar(
        title: Text(settings?.siteName ?? 'ManasFresh'),
        actions: [
          IconButton(
            tooltip: 'Search',
            icon: const Icon(Icons.search),
            onPressed: () => Navigator.push(
              context,
              MaterialPageRoute(
                builder: (_) => const ProductsScreen(autofocusSearch: true),
              ),
            ),
          ),
        ],
      ),
      body: body,
    );
  }
}

class _Section extends StatelessWidget {
  const _Section({required this.title});

  final String title;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 20, 16, 8),
    child: Semantics(
      header: true,
      child: Text(title, style: Theme.of(context).textTheme.titleMedium),
    ),
  );
}

class _ProductGrid extends StatelessWidget {
  const _ProductGrid({
    required this.products,
    this.shrinkWrap = false,
    this.controller,
  });

  final List<Product> products;
  final bool shrinkWrap;
  final ScrollController? controller;

  @override
  Widget build(BuildContext context) => GridView.builder(
    controller: controller,
    shrinkWrap: shrinkWrap,
    physics: shrinkWrap ? const NeverScrollableScrollPhysics() : null,
    padding: const EdgeInsets.all(12),
    gridDelegate: const SliverGridDelegateWithMaxCrossAxisExtent(
      maxCrossAxisExtent: 220,
      childAspectRatio: 0.62,
      mainAxisSpacing: 8,
      crossAxisSpacing: 8,
    ),
    itemCount: products.length,
    itemBuilder: (ctx, i) => ProductCard(product: products[i]),
  );
}

class ProductCard extends StatelessWidget {
  const ProductCard({super.key, required this.product});

  final Product product;

  @override
  Widget build(BuildContext context) => Card(
    clipBehavior: Clip.antiAlias,
    child: InkWell(
      onTap: () => Navigator.push(
        context,
        MaterialPageRoute(builder: (_) => ProductScreen(productId: product.id)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          // The image takes the remaining height so text scaling never overflows the tile.
          Expanded(
            child: NetImage(product.imageUrl, semanticLabel: product.name),
          ),
          Padding(
            padding: const EdgeInsets.all(8),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  product.name,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
                const SizedBox(height: 4),
                PriceText(
                  price: product.effectivePrice,
                  original: product.salePrice != null ? product.price : null,
                ),
              ],
            ),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(8, 0, 8, 8),
            child: product.inStock
                ? FilledButton.tonalIcon(
                    onPressed: () => addToCartFlow(context, product),
                    icon: const Icon(Icons.add_shopping_cart, size: 18),
                    label: const Text('Add'),
                  )
                : const OutlinedButton(
                    onPressed: null,
                    child: Text('Out of stock'),
                  ),
          ),
        ],
      ),
    ),
  );
}

class ProductsScreen extends StatefulWidget {
  const ProductsScreen({
    super.key,
    this.categoryId,
    this.title,
    this.autofocusSearch = false,
  });

  final int? categoryId;
  final String? title;
  final bool autofocusSearch;

  @override
  State<ProductsScreen> createState() => _ProductsScreenState();
}

class _ProductsScreenState extends State<ProductsScreen> {
  final _search = TextEditingController();
  final _scroll = ScrollController();
  late final CatalogProvider _catalog;
  bool _ownProvider = false;
  String _sort = 'newest';

  @override
  void initState() {
    super.initState();
    // Pushed screens get their own list state so the Shop tab keeps its filters.
    final shared = context.read<CatalogProvider>();
    if (widget.categoryId != null || widget.autofocusSearch) {
      _catalog = CatalogProvider(context.read<ManasFreshApi>());
      _ownProvider = true;
    } else {
      _catalog = shared;
    }
    _scroll.addListener(() {
      if (_scroll.position.pixels > _scroll.position.maxScrollExtent - 300) {
        _catalog.loadMore();
      }
    });
    WidgetsBinding.instance.addPostFrameCallback(
      (_) => _catalog.search(category: widget.categoryId, sortBy: _sort),
    );
  }

  @override
  void dispose() {
    _search.dispose();
    _scroll.dispose();
    if (_ownProvider) _catalog.dispose();
    super.dispose();
  }

  void _run() => _catalog.search(
    q: _search.text.trim().isEmpty ? null : _search.text.trim(),
    category: widget.categoryId,
    sortBy: _sort,
  );

  @override
  Widget build(BuildContext context) =>
      ChangeNotifierProvider<CatalogProvider>.value(
        value: _catalog,
        child: Consumer<CatalogProvider>(
          builder: (context, c, _) {
            Widget list;
            if (c.status == LoadStatus.error && c.products.isEmpty) {
              list = ErrorView(message: c.error!.message, onRetry: _run);
            } else if (c.isLoading && c.products.isEmpty) {
              list = const LoadingView();
            } else if (c.products.isEmpty) {
              list = const EmptyView(
                icon: Icons.search_off,
                message: 'No products match your search.',
              );
            } else {
              list = RefreshIndicator(
                onRefresh: () async => _run(),
                child: _ProductGrid(products: c.products, controller: _scroll),
              );
            }
            return Scaffold(
              appBar: AppBar(title: Text(widget.title ?? 'Shop')),
              body: Column(
                children: [
                  Padding(
                    padding: const EdgeInsets.fromLTRB(12, 12, 12, 0),
                    child: Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _search,
                            autofocus: widget.autofocusSearch,
                            maxLength: 100,
                            textInputAction: TextInputAction.search,
                            onSubmitted: (_) => _run(),
                            decoration: InputDecoration(
                              labelText: 'Search products',
                              counterText: '',
                              prefixIcon: const Icon(Icons.search),
                              isDense: true,
                              suffixIcon: IconButton(
                                tooltip: 'Search',
                                icon: const Icon(Icons.arrow_forward),
                                onPressed: _run,
                              ),
                            ),
                          ),
                        ),
                        const SizedBox(width: 8),
                        DropdownButton<String>(
                          value: _sort,
                          onChanged: (v) {
                            setState(() => _sort = v ?? 'newest');
                            _run();
                          },
                          items: const [
                            DropdownMenuItem(
                              value: 'newest',
                              child: Text('Newest'),
                            ),
                            DropdownMenuItem(
                              value: 'price_asc',
                              child: Text('Price ↑'),
                            ),
                            DropdownMenuItem(
                              value: 'price_desc',
                              child: Text('Price ↓'),
                            ),
                            DropdownMenuItem(
                              value: 'name_asc',
                              child: Text('Name'),
                            ),
                            DropdownMenuItem(
                              value: 'popular',
                              child: Text('Popular'),
                            ),
                          ],
                        ),
                      ],
                    ),
                  ),
                  Expanded(child: list),
                  if (c.loadingMore) const LinearProgressIndicator(),
                ],
              ),
            );
          },
        ),
      );
}

class ProductScreen extends StatefulWidget {
  const ProductScreen({super.key, required this.productId});

  final int productId;

  @override
  State<ProductScreen> createState() => _ProductScreenState();
}

class _ProductScreenState extends State<ProductScreen> {
  late Future<Product> _future;
  int _qty = 1;

  @override
  void initState() {
    super.initState();
    _future = context.read<ManasFreshApi>().product(widget.productId);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const Text('Product')),
    body: FutureBuilder<Product>(
      future: _future,
      builder: (ctx, snap) {
        if (snap.hasError) {
          return ErrorView(
            message: errorText(snap.error!),
            onRetry: () => setState(
              () => _future = context.read<ManasFreshApi>().product(
                widget.productId,
              ),
            ),
          );
        }
        if (!snap.hasData) return const LoadingView();
        final p = snap.data!;
        return ListView(
          padding: const EdgeInsets.only(bottom: 24),
          children: [
            AspectRatio(
              aspectRatio: 1.2,
              child: p.images.length > 1
                  ? PageView(
                      children: [
                        for (final u in p.images)
                          NetImage(
                            u,
                            fit: BoxFit.contain,
                            semanticLabel: p.name,
                          ),
                      ],
                    )
                  : NetImage(
                      p.imageUrl,
                      fit: BoxFit.contain,
                      semanticLabel: p.name,
                    ),
            ),
            Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    p.name,
                    style: Theme.of(context).textTheme.headlineSmall,
                  ),
                  if (p.categoryName != null)
                    Text(
                      p.categoryName!,
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                  const SizedBox(height: 8),
                  PriceText(
                    price: p.effectivePrice,
                    original: p.salePrice != null ? p.price : null,
                  ),
                  Text(
                    'Inclusive of ${p.gstPercent}% GST · shipping calculated at checkout',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  const SizedBox(height: 12),
                  if (p.shortDescription != null) Text(p.shortDescription!),
                  const SizedBox(height: 16),
                  if (p.inStock) ...[
                    if (p.lowStock)
                      Text(
                        'Only a few left',
                        style: TextStyle(color: Colors.orange.shade800),
                      ),
                    Row(
                      children: [
                        IconButton.outlined(
                          tooltip: 'Decrease quantity',
                          onPressed: _qty > 1
                              ? () => setState(() => _qty--)
                              : null,
                          icon: const Icon(Icons.remove),
                        ),
                        Padding(
                          padding: const EdgeInsets.symmetric(horizontal: 16),
                          child: Text(
                            '$_qty',
                            style: Theme.of(context).textTheme.titleLarge,
                          ),
                        ),
                        IconButton.outlined(
                          tooltip: 'Increase quantity',
                          onPressed: _qty < p.stockAvailable
                              ? () => setState(() => _qty++)
                              : null,
                          icon: const Icon(Icons.add),
                        ),
                        const SizedBox(width: 16),
                        Expanded(
                          child: FilledButton.icon(
                            onPressed: () =>
                                addToCartFlow(context, p, qty: _qty),
                            icon: const Icon(Icons.add_shopping_cart),
                            label: const Text('Add to cart'),
                          ),
                        ),
                      ],
                    ),
                  ] else
                    Text(
                      'Out of stock',
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  if ((p.descriptionHtml ?? '').isNotEmpty) ...[
                    const SizedBox(height: 24),
                    Text(
                      'Description',
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    const SizedBox(height: 8),
                    Text(htmlToText(p.descriptionHtml)),
                  ],
                  const SizedBox(height: 12),
                  Text(
                    'SKU ${p.sku}${p.weightKg != null ? ' · ${p.weightKg} kg' : ''}',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                ],
              ),
            ),
          ],
        );
      },
    ),
  );
}
