<?php

declare(strict_types=1);

namespace ManasFresh\Services;

/**
 * Strict allowlist HTML sanitizer for admin-authored rich content (blog posts, About Us).
 * Unknown elements are unwrapped (text kept); dangerous elements are dropped entirely;
 * only safe attributes and http(s)/mailto/relative URLs survive.
 */
final class HtmlSanitizer
{
    private const ALLOWED = [
        'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'blockquote' => [],
        'a' => ['href', 'title'], 'img' => ['src', 'alt', 'width', 'height'], 'hr' => [],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => [], 'td' => [],
    ];
    private const DROP = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta', 'base', 'template', 'noscript', 'frame', 'frameset', 'applet'];

    public static function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="mf-root">' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('mf-root') ?? $doc->documentElement;
        if ($root === null) {
            return '';
        }
        self::walk($root);
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        return trim($out);
    }

    private static function walk(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, self::DROP, true)) {
                    $node->removeChild($child);
                    continue;
                }
                if (!array_key_exists($tag, self::ALLOWED)) {
                    self::walk($child);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                foreach (iterator_to_array($child->attributes) as $attr) {
                    $name = strtolower($attr->name);
                    if (!in_array($name, self::ALLOWED[$tag], true)) {
                        $child->removeAttribute($attr->name);
                        continue;
                    }
                    if (in_array($name, ['href', 'src'], true) && !self::safeUrl($attr->value, $name === 'href')) {
                        $child->removeAttribute($attr->name);
                    }
                    if (in_array($name, ['width', 'height'], true) && !preg_match('/^\d{1,4}$/', $attr->value)) {
                        $child->removeAttribute($attr->name);
                    }
                }
                if ($tag === 'a') {
                    $child->setAttribute('rel', 'nofollow noopener noreferrer');
                }
                if ($tag === 'img') {
                    $child->setAttribute('loading', 'lazy');
                }
                self::walk($child);
            } elseif ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction || $child instanceof \DOMCdataSection) {
                $node->removeChild($child);
            }
        }
    }

    public static function safeUrl(string $url, bool $allowMailto): bool
    {
        $u = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $u = preg_replace('/[\x00-\x20]+/', '', $u) ?? '';
        if ($u === '') {
            return false;
        }
        if (preg_match('#^https?://#i', $u)) {
            return filter_var($u, FILTER_VALIDATE_URL) !== false;
        }
        if ($allowMailto && preg_match('/^mailto:[^\s<>"]+@[^\s<>"]+$/i', $u)) {
            return true;
        }
        // Relative app paths (no scheme, not protocol-relative)
        return (bool) preg_match('#^(/(?!/)|[A-Za-z0-9_-])[A-Za-z0-9_\-./?=&%\#]*$#', $u) && !preg_match('/^[a-z][a-z0-9+.-]*:/i', $u);
    }

    /** Plain text version for excerpts/meta descriptions. */
    public static function toText(?string $html, int $limit = 300): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $html)) ?? '');
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
    }
}
