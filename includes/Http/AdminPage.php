<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\ErrorHandler;
use ManasFresh\Core\Request;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Url;
use ManasFresh\Services\AdminAuth;

/**
 * Admin controller helper: authentication, CSRF on every POST, POST-redirect-GET with flash messages,
 * and a separate sidebar layout from the storefront.
 */
final class AdminPage
{
    public static array $admin = [];
    public static array $errors = [];
    public static array $old = [];

    public static function start(bool $requireAuth = true): array
    {
        ErrorHandler::setRenderer(static function (\Throwable $e): void {
            if (!headers_sent()) {
                http_response_code(500);
            }
            echo '<!doctype html><meta charset="utf-8"><title>Error</title><p>Something went wrong. Reference: ' . e(Request::id()) . '</p>';
        });
        if (!Config::isInstalled()) {
            http_response_code(503);
            exit('Not installed.');
        }
        SecurityHeaders::send();
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if ($requireAuth) {
            try {
                self::$admin = AdminAuth::require();
            } catch (ApiException $e) {
                http_response_code($e->status);
                header('Content-Type: text/html; charset=UTF-8');
                echo '<!doctype html><meta charset="utf-8"><title>Error</title><p>' . e($e->getMessage()) . '</p><p><a href="' . e(url('admin/index.php')) . '">Back to admin</a></p>';
                exit;
            }
        } else {
            Session::start(Session::ADMIN);
        }
        return self::$admin;
    }

    public static function isPost(): bool
    {
        return Request::method() === 'POST';
    }

    public static function post(string $key, mixed $default = null): mixed
    {
        $v = $_POST[$key] ?? $default;
        return is_string($v) ? trim($v) : $v;
    }

    /**
     * Runs a POST action. ApiException → field errors/flash and the form is re-rendered with old input.
     * On success → flash + redirect (POST-redirect-GET).
     */
    public static function handle(callable $action, string $successMessage, string $redirectTo): void
    {
        try {
            $result = $action();
            Session::flash('success', $successMessage);
            Url::redirect(is_string($result) && $result !== '' ? $result : $redirectTo);
        } catch (ApiException $e) {
            self::$errors = $e->fieldErrors;
            self::$old = $_POST;
            Session::flash('danger', $e->getMessage());
            http_response_code($e->status >= 400 && $e->status < 500 ? $e->status : 422);
        }
    }

    public static function intParam(string $name, bool $required = true): ?int
    {
        $v = $_GET[$name] ?? $_POST[$name] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                http_response_code(404);
                exit('Not found.');
            }
            return null;
        }
        if (!is_string($v) || !preg_match('/^[1-9]\d{0,18}$/', $v)) {
            http_response_code(404);
            exit('Not found.');
        }
        return (int) $v;
    }

    public static function header(string $title, string $active = ''): void
    {
        $admin = self::$admin;
        $flash = Session::takeFlash();
        require MF_ROOT . '/includes/views/admin/header.php';
    }

    public static function footer(): void
    {
        require MF_ROOT . '/includes/views/admin/footer.php';
    }

    public static function fieldError(string $field): string
    {
        return isset(self::$errors[$field]) ? '<div class="invalid-feedback d-block">' . e(self::$errors[$field]) . '</div>' : '';
    }

    public static function invalid(string $field): string
    {
        return isset(self::$errors[$field]) ? ' is-invalid' : '';
    }

    public static function old(string $field, mixed $default = ''): string
    {
        $v = self::$old[$field] ?? $default;
        return is_scalar($v) || $v === null ? (string) $v : '';
    }

    /** Pagination helper for admin lists. @return array{0:int,1:int} */
    public static function page(int $size = 25): array
    {
        $p = $_GET['page'] ?? '1';
        $page = is_string($p) && preg_match('/^\d{1,6}$/', $p) && (int) $p > 0 ? (int) $p : 1;
        return [$page, $size];
    }

    public static function pager(int $total, int $page, int $size, array $query = []): string
    {
        $pages = (int) ceil($total / $size);
        if ($pages <= 1) {
            return '';
        }
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
        $out = '<nav aria-label="Pages"><ul class="pagination pagination-sm flex-wrap">';
        for ($i = max(1, $page - 5); $i <= min($pages, $page + 5); $i++) {
            $q = $query + ['page' => $i];
            $q['page'] = $i;
            $out .= '<li class="page-item' . ($i === $page ? ' active' : '') . '"><a class="page-link" href="' . e(url('admin/' . $script, $q)) . '">' . $i . '</a></li>';
        }
        return $out . '</ul></nav>';
    }
}
