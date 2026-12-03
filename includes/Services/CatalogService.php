<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Money;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;

/**
 * Categories and products: public listing/search and admin CRUD with invariant checks.
 */
final class CatalogService
{
    /** Search covers name, SKU and short description. */
    public const SEARCH_FIELDS = ['name', 'sku', 'short_description'];
    public const FILTERS = ['q', 'category_id', 'category', 'min_price', 'max_price', 'featured', 'in_stock', 'sort', 'page', 'page_size'];
    public const SORTS = [
        'newest' => 'p.created_at DESC, p.id DESC',
        'price_asc' => 'effective_price ASC, p.id ASC',
        'price_desc' => 'effective_price DESC, p.id DESC',
        'name_asc' => 'p.name ASC, p.id ASC',
        'popular' => 'p.views DESC, p.id DESC',
    ];

    // ---- Categories ---------------------------------------------------------------------

    public static function activeCategories(): array
    {
        $rows = Database::all(
            "SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.status = 'active') AS product_count
               FROM categories c WHERE c.status = 'active' ORDER BY c.display_order ASC, c.name ASC, c.id ASC"
        );
        return array_map([self::class, 'presentCategory'], $rows);
    }

    public static function presentCategory(array $c): array
    {
        return [
            'id' => (int) $c['id'],
            'parent_id' => $c['parent_id'] !== null ? (int) $c['parent_id'] : null,
            'name' => $c['name'],
            'slug' => $c['slug'],
            'description' => $c['description'],
            'image_url' => Url::upload($c['image']),
            'display_order' => (int) $c['display_order'],
            'product_count' => isset($c['product_count']) ? (int) $c['product_count'] : null,
        ];
    }

    public static function categoryBySlug(string $slug): ?array
    {
        return Database::one("SELECT * FROM categories WHERE slug = ? AND status = 'active'", [$slug]);
    }

    // ---- Products (public) --------------------------------------------------------------

    /**
     * Validates listing parameters. Unknown parameters, sort keys or out-of-range values are rejected (422).
     */
    public static function parseListQuery(array $query): array
    {
        $v = Validator::make($query)->only(self::FILTERS)
            ->string('q', false, 100, 0, null, 'Search')
            ->int('category_id', false, 1, PHP_INT_MAX, 'Category')
            ->string('category', false, 190, 1, '/^[a-z0-9-]+$/', 'Category slug')
            ->decimal('min_price', false, '0', '10000000', 2, 'Minimum price')
            ->decimal('max_price', false, '0', '10000000', 2, 'Maximum price')
            ->bool('featured')
            ->bool('in_stock')
            ->enum('sort', array_keys(self::SORTS), false, 'newest', 'Sort')
            ->int('page', false, 1, 100000, 'Page')
            ->int('page_size', false, 1, 100, 'Page size');
        $d = $v->validated();
        if ($d['min_price'] !== null && $d['max_price'] !== null && (float) $d['min_price'] > (float) $d['max_price']) {
            throw ApiException::validation(['min_price' => 'Minimum price cannot exceed maximum price.']);
        }
        $d['page'] ??= 1;
        $d['page_size'] ??= 20;
        $d['sort'] ??= 'newest';
        return $d;
    }

    /** @return array{items:array,page:int,page_size:int,total:int,total_pages:int} */
    public static function listProducts(array $f): array
    {
        $where = ["p.status = 'active'"];
        $params = [];
        if (($f['q'] ?? null) !== null && $f['q'] !== '') {
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.short_description LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        if (($f['category_id'] ?? null) !== null) {
            $where[] = 'p.category_id = ?';
            $params[] = $f['category_id'];
        }
        if (($f['category'] ?? null) !== null) {
            $where[] = "p.category_id = (SELECT id FROM categories WHERE slug = ? AND status = 'active')";
            $params[] = $f['category'];
        }
        $eff = 'COALESCE(p.sale_price, p.price)';
        if (($f['min_price'] ?? null) !== null) {
            $where[] = "$eff >= ?";
            $params[] = $f['min_price'];
        }
        if (($f['max_price'] ?? null) !== null) {
            $where[] = "$eff <= ?";
            $params[] = $f['max_price'];
        }
        if (!empty($f['featured'])) {
            $where[] = 'p.is_featured = 1';
        }
        if (!empty($f['in_stock'])) {
            $where[] = 'p.stock > 0';
        }
        $where[] = "(p.category_id IS NULL OR EXISTS (SELECT 1 FROM categories c2 WHERE c2.id = p.category_id AND c2.status = 'active'))";
        $w = implode(' AND ', $where);
        $order = self::SORTS[$f['sort'] ?? 'newest'];
        $total = (int) Database::value("SELECT COUNT(*) FROM products p WHERE $w", $params);
        $page = (int) $f['page'];
        $size = (int) $f['page_size'];
        $rows = Database::all(
            "SELECT p.*, $eff AS effective_price, c.name AS category_name, c.slug AS category_slug
               FROM products p LEFT JOIN categories c ON c.id = p.category_id
              WHERE $w ORDER BY $order LIMIT ? OFFSET ?",
            [...$params, $size, ($page - 1) * $size]
        );
        return [
            'items' => array_map([self::class, 'presentProduct'], $rows),
            'page' => $page,
            'page_size' => $size,
            'total' => $total,
            'total_pages' => (int) ceil($total / $size),
        ];
    }

    public static function featured(int $limit = 8): array
    {
        $rows = Database::all(
            "SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM products p LEFT JOIN categories c ON c.id = p.category_id
              WHERE p.status = 'active' AND p.is_featured = 1 ORDER BY p.updated_at DESC, p.id DESC LIMIT ?",
            [$limit]
        );
        return array_map([self::class, 'presentProduct'], $rows);
    }

    public static function activeProduct(int $id): ?array
    {
        return Database::one(
            "SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM products p LEFT JOIN categories c ON c.id = p.category_id
              WHERE p.id = ? AND p.status = 'active'",
            [$id]
        );
    }

    public static function activeProductBySlug(string $slug): ?array
    {
        return Database::one(
            "SELECT p.*, c.name AS category_name, c.slug AS category_slug FROM products p LEFT JOIN categories c ON c.id = p.category_id
              WHERE p.slug = ? AND p.status = 'active'",
            [$slug]
        );
    }

    public static function incrementViews(int $id): void
    {
        Database::exec('UPDATE products SET views = views + 1 WHERE id = ?', [$id]);
    }

    public static function images(?string $json): array
    {
        $list = $json ? json_decode($json, true) : [];
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    public static function presentProduct(array $p, bool $detail = false): array
    {
        $images = array_values(array_filter(array_map([Url::class, 'upload'], self::images($p['images'] ?? null))));
        $price = Money::normalize($p['price']);
        $sale = $p['sale_price'] !== null ? Money::normalize($p['sale_price']) : null;
        $low = Settings::int('low_stock_threshold', 5);
        $stock = (int) $p['stock'];
        $out = [
            'id' => (int) $p['id'],
            'sku' => $p['sku'],
            'name' => $p['name'],
            'slug' => $p['slug'],
            'short_description' => $p['short_description'],
            'category' => $p['category_id'] !== null ? [
                'id' => (int) $p['category_id'],
                'name' => $p['category_name'] ?? null,
                'slug' => $p['category_slug'] ?? null,
            ] : null,
            'price' => $price,
            'sale_price' => $sale,
            'effective_price' => $sale ?? $price,
            'gst_percent' => Money::normalize($p['gst_percent']),
            'price_includes_gst' => true,
            'in_stock' => $stock > 0,
            'low_stock' => $stock > 0 && $stock <= $low,
            'stock_available' => $stock > 0 ? min($stock, 100) : 0,
            'image_url' => $images[0] ?? null,
            'images' => $images,
            'is_featured' => (int) $p['is_featured'] === 1,
        ];
        if ($detail) {
            $out += [
                'description' => HtmlSanitizer::clean($p['description'] ?? ''),
                'hsn_code' => $p['hsn_code'],
                'weight_kg' => $p['weight'],
                'dimensions_cm' => ['length' => $p['length'], 'width' => $p['width'], 'height' => $p['height']],
                'created_at' => Time::iso($p['created_at']),
                'updated_at' => Time::iso($p['updated_at']),
            ];
        }
        return $out;
    }

    // ---- Admin --------------------------------------------------------------------------

    public static function slugify(string $text): string
    {
        $s = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text), '-'));
        return $s !== '' ? substr($s, 0, 180) : 'item-' . bin2hex(random_bytes(3));
    }

    public static function validateProduct(array $input): array
    {
        $v = Validator::make($input)
            ->string('name', true, 190, 2, null, 'Name')
            ->string('sku', true, 80, 1, '/^[A-Za-z0-9._-]+$/', 'SKU')
            ->string('slug', false, 190, 1, '/^[a-z0-9-]+$/', 'Slug')
            ->int('category_id', false, 1, PHP_INT_MAX, 'Category')
            ->string('short_description', false, 500, 0, null, 'Short description')
            ->string('description', false, 65000, 0, null, 'Description')
            ->decimal('price', true, '0.01', '9999999', 2, 'Price', false)
            ->decimal('sale_price', false, '0.01', '9999999', 2, 'Sale price', false)
            ->int('stock', true, 0, 1000000, 'Stock')
            ->decimal('weight', true, '0', '1000', 3, 'Weight (kg)')
            ->decimal('length', true, '0', '500', 2, 'Length (cm)')
            ->decimal('width', true, '0', '500', 2, 'Width (cm)')
            ->decimal('height', true, '0', '500', 2, 'Height (cm)')
            ->string('hsn_code', false, 30, 0, '/^[0-9]{4,8}$/', 'HSN code')
            ->decimal('gst_percent', true, '0', '100', 2, 'GST %')
            ->enum('status', ['active', 'inactive', 'draft'], true, 'draft', 'Status')
            ->bool('is_featured');
        $d = $v->validated();
        if ($d['sale_price'] !== null && Money::toPaise($d['sale_price']) > Money::toPaise($d['price'])) {
            throw ApiException::validation(['sale_price' => 'Sale price must be greater than 0 and not more than the price.']);
        }
        if ($d['category_id'] !== null && Database::value('SELECT id FROM categories WHERE id = ?', [$d['category_id']]) === null) {
            throw ApiException::validation(['category_id' => 'Category not found.']);
        }
        $d['slug'] = $d['slug'] ?: self::slugify($d['name']);
        $d['description'] = HtmlSanitizer::clean($d['description']);
        return $d;
    }

    /** @param string[] $images relative image paths */
    public static function saveProduct(?int $id, array $d, array $images): array
    {
        $cols = ['category_id', 'sku', 'name', 'slug', 'short_description', 'description', 'price', 'sale_price', 'stock', 'weight', 'length', 'width', 'height', 'hsn_code', 'gst_percent', 'status', 'is_featured', 'images'];
        $d['images'] = json_encode(array_values($images));
        $d['is_featured'] = (int) $d['is_featured'];
        $vals = array_map(static fn ($c) => $d[$c] ?? null, $cols);
        try {
            if ($id === null) {
                $id = Database::insert('INSERT INTO products (' . implode(',', array_map(fn ($c) => "`$c`", $cols)) . ') VALUES (' . Database::placeholders(count($cols)) . ')', $vals);
                $before = null;
            } else {
                $before = Database::one('SELECT * FROM products WHERE id = ?', [$id]);
                if ($before === null) {
                    throw ApiException::notFound('Product not found.');
                }
                Database::exec('UPDATE products SET ' . implode(', ', array_map(fn ($c) => "`$c` = ?", $cols)) . ' WHERE id = ?', [...$vals, $id]);
            }
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                $field = str_contains($e->getMessage(), 'uniq_products_sku') ? 'sku' : 'slug';
                throw ApiException::validation([$field => 'This ' . strtoupper($field) . ' is already used by another product.']);
            }
            throw $e;
        }
        return [$before, Database::one('SELECT * FROM products WHERE id = ?', [$id])];
    }

    public static function validateCategory(array $input): array
    {
        $d = Validator::make($input)
            ->string('name', true, 150, 2, null, 'Name')
            ->string('slug', false, 190, 1, '/^[a-z0-9-]+$/', 'Slug')
            ->string('description', false, 2000, 0, null, 'Description')
            ->int('parent_id', false, 1, PHP_INT_MAX, 'Parent')
            ->int('display_order', false, 0, 100000, 'Display order')
            ->enum('status', ['active', 'inactive'], true, 'active', 'Status')
            ->validated();
        $d['slug'] = $d['slug'] ?: self::slugify($d['name']);
        $d['display_order'] ??= 0;
        return $d;
    }

    public static function saveCategory(?int $id, array $d, ?string $image): array
    {
        if ($id !== null && $d['parent_id'] === $id) {
            throw ApiException::validation(['parent_id' => 'A category cannot be its own parent.']);
        }
        if ($d['parent_id'] !== null && Database::value('SELECT id FROM categories WHERE id = ?', [$d['parent_id']]) === null) {
            throw ApiException::validation(['parent_id' => 'Parent category not found.']);
        }
        try {
            if ($id === null) {
                $id = Database::insert('INSERT INTO categories (parent_id, name, slug, description, image, display_order, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$d['parent_id'], $d['name'], $d['slug'], $d['description'], $image, $d['display_order'], $d['status']]);
                $before = null;
            } else {
                $before = Database::one('SELECT * FROM categories WHERE id = ?', [$id]);
                if ($before === null) {
                    throw ApiException::notFound('Category not found.');
                }
                Database::exec('UPDATE categories SET parent_id = ?, name = ?, slug = ?, description = ?, image = ?, display_order = ?, status = ? WHERE id = ?',
                    [$d['parent_id'], $d['name'], $d['slug'], $d['description'], $image, $d['display_order'], $d['status'], $id]);
            }
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw ApiException::validation(['slug' => 'This slug is already used.']);
            }
            throw $e;
        }
        return [$before, Database::one('SELECT * FROM categories WHERE id = ?', [$id])];
    }

    /** Inventory adjustment by an admin (audited by the caller). */
    public static function adjustStock(int $productId, int $newStock): array
    {
        if ($newStock < 0 || $newStock > 1000000) {
            throw ApiException::validation(['stock' => 'Stock must be between 0 and 1,000,000.']);
        }
        return Database::transaction(static function () use ($productId, $newStock): array {
            $before = Database::one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$productId]);
            if ($before === null) {
                throw ApiException::notFound('Product not found.');
            }
            Database::exec('UPDATE products SET stock = ? WHERE id = ?', [$newStock, $productId]);
            return [$before, Database::one('SELECT * FROM products WHERE id = ?', [$productId])];
        });
    }
}
