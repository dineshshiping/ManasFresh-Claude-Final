<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Database;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Time;
use ManasFresh\Core\Url;
use ManasFresh\Core\Validator;

/**
 * Blog posts, hero slides and About Us content.
 */
final class ContentService
{
    public static function activeSlides(): array
    {
        $rows = Database::all("SELECT * FROM hero_slides WHERE status = 'active' ORDER BY display_order ASC, id ASC LIMIT 10");
        return array_map(static fn ($s) => [
            'id' => (int) $s['id'],
            'title' => $s['title'],
            'subtitle' => $s['subtitle'],
            'image_url' => Url::upload($s['image']),
            'button_text' => $s['button_text'],
            'button_link' => self::safeLink($s['button_link']),
            'display_order' => (int) $s['display_order'],
        ], $rows);
    }

    /** Slide links must be same-site relative paths or https URLs. */
    public static function safeLink(?string $link): ?string
    {
        if ($link === null || $link === '') {
            return null;
        }
        if (preg_match('#^https://#', $link) && filter_var($link, FILTER_VALIDATE_URL)) {
            return $link;
        }
        if (preg_match('#^[A-Za-z0-9_\-./?=&%]+$#', $link) && !str_starts_with($link, '//') && !str_contains($link, '..')) {
            return Url::to($link);
        }
        return null;
    }

    public static function about(): array
    {
        return [
            'title' => 'About ' . Settings::get('site_name', 'ManasFresh'),
            'content_html' => HtmlSanitizer::clean(Settings::get('about_us_content', '')),
            'site_email' => Settings::get('site_email'),
            'site_phone' => Settings::get('site_phone'),
            'site_address' => Settings::get('site_address'),
        ];
    }

    public static function parseBlogQuery(array $q): array
    {
        $d = Validator::make($q)->only(['page', 'page_size', 'q'])
            ->int('page', false, 1, 100000, 'Page')
            ->int('page_size', false, 1, 100, 'Page size')
            ->string('q', false, 100, 0, null, 'Search')
            ->validated();
        $d['page'] ??= 1;
        $d['page_size'] ??= 20;
        return $d;
    }

    public static function publishedBlogs(array $f): array
    {
        $where = "status = 'published' AND published_at IS NOT NULL AND published_at <= UTC_TIMESTAMP()";
        $params = [];
        if (($f['q'] ?? null) !== null && $f['q'] !== '') {
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            $where .= ' AND (title LIKE ? OR excerpt LIKE ?)';
            array_push($params, $like, $like);
        }
        $total = (int) Database::value("SELECT COUNT(*) FROM blog_posts WHERE $where", $params);
        $rows = Database::all(
            "SELECT id, title, slug, excerpt, image, views, published_at, content FROM blog_posts WHERE $where ORDER BY published_at DESC, id DESC LIMIT ? OFFSET ?",
            [...$params, $f['page_size'], ($f['page'] - 1) * $f['page_size']]
        );
        return [
            'items' => array_map(static fn ($b) => self::presentBlog($b, false), $rows),
            'page' => $f['page'],
            'page_size' => $f['page_size'],
            'total' => $total,
            'total_pages' => (int) ceil($total / $f['page_size']),
        ];
    }

    public static function publishedBlog(int|string $idOrSlug): ?array
    {
        $col = is_int($idOrSlug) ? 'id' : 'slug';
        $row = Database::one(
            "SELECT * FROM blog_posts WHERE $col = ? AND status = 'published' AND published_at IS NOT NULL AND published_at <= UTC_TIMESTAMP()",
            [$idOrSlug]
        );
        if ($row !== null) {
            Database::exec('UPDATE blog_posts SET views = views + 1 WHERE id = ?', [(int) $row['id']]);
        }
        return $row;
    }

    public static function presentBlog(array $b, bool $detail): array
    {
        $out = [
            'id' => (int) $b['id'],
            'title' => $b['title'],
            'slug' => $b['slug'],
            'excerpt' => $b['excerpt'] ?: HtmlSanitizer::toText($b['content'] ?? '', 200),
            'image_url' => Url::upload($b['image']),
            'views' => (int) $b['views'],
            'published_at' => Time::iso($b['published_at']),
        ];
        if ($detail) {
            $out['content_html'] = HtmlSanitizer::clean($b['content']);
        }
        return $out;
    }

    // ---- Admin --------------------------------------------------------------------------

    public static function saveBlog(?int $id, array $input, ?string $image, int $adminId): array
    {
        $d = Validator::make($input)
            ->string('title', true, 190, 3, null, 'Title')
            ->string('slug', false, 190, 1, '/^[a-z0-9-]+$/', 'Slug')
            ->string('excerpt', false, 500, 0, null, 'Excerpt')
            ->string('content', true, 500000, 1, null, 'Content')
            ->enum('status', ['draft', 'published', 'inactive'], true, 'draft', 'Status')
            ->validated();
        $d['slug'] = $d['slug'] ?: CatalogService::slugify($d['title']);
        $d['content'] = HtmlSanitizer::clean($d['content']);
        try {
            if ($id === null) {
                $id = Database::insert(
                    'INSERT INTO blog_posts (title, slug, excerpt, content, image, status, published_at, created_by_admin_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$d['title'], $d['slug'], $d['excerpt'], $d['content'], $image, $d['status'], $d['status'] === 'published' ? Time::utcNow() : null, $adminId]
                );
                $before = null;
            } else {
                $before = Database::one('SELECT * FROM blog_posts WHERE id = ?', [$id]);
                if ($before === null) {
                    throw ApiException::notFound('Post not found.');
                }
                $publishedAt = $before['published_at'] ?? ($d['status'] === 'published' ? Time::utcNow() : null);
                Database::exec('UPDATE blog_posts SET title = ?, slug = ?, excerpt = ?, content = ?, image = ?, status = ?, published_at = ? WHERE id = ?',
                    [$d['title'], $d['slug'], $d['excerpt'], $d['content'], $image, $d['status'], $publishedAt, $id]);
            }
        } catch (\PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw ApiException::validation(['slug' => 'This slug is already used.']);
            }
            throw $e;
        }
        return [$before, Database::one('SELECT * FROM blog_posts WHERE id = ?', [$id])];
    }

    public static function saveSlide(?int $id, array $input, ?string $image): array
    {
        $d = Validator::make($input)
            ->string('title', true, 190, 2, null, 'Title')
            ->string('subtitle', false, 500, 0, null, 'Subtitle')
            ->string('button_text', false, 80, 0, null, 'Button text')
            ->string('button_link', false, 255, 0, null, 'Button link')
            ->int('display_order', false, 0, 100000, 'Display order')
            ->enum('status', ['active', 'inactive'], true, 'active', 'Status')
            ->validated();
        if ($d['button_link'] !== null && self::safeLink($d['button_link']) === null) {
            throw ApiException::validation(['button_link' => 'Use a relative path (e.g. products.php) or an https:// URL.']);
        }
        if ($image === null) {
            throw ApiException::validation(['image' => 'A slide image is required.']);
        }
        if ($id === null) {
            $id = Database::insert('INSERT INTO hero_slides (title, subtitle, image, button_text, button_link, display_order, status) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$d['title'], $d['subtitle'], $image, $d['button_text'], $d['button_link'], $d['display_order'] ?? 0, $d['status']]);
            $before = null;
        } else {
            $before = Database::one('SELECT * FROM hero_slides WHERE id = ?', [$id]);
            if ($before === null) {
                throw ApiException::notFound('Slide not found.');
            }
            Database::exec('UPDATE hero_slides SET title = ?, subtitle = ?, image = ?, button_text = ?, button_link = ?, display_order = ?, status = ? WHERE id = ?',
                [$d['title'], $d['subtitle'], $image, $d['button_text'], $d['button_link'], $d['display_order'] ?? 0, $d['status'], $id]);
        }
        return [$before, Database::one('SELECT * FROM hero_slides WHERE id = ?', [$id])];
    }
}
