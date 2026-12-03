<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\ErrorHandler;
use ManasFresh\Core\Request;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Session;
use ManasFresh\Core\Settings;
use ManasFresh\Core\Url;
use ManasFresh\Services\AdminAuth;

/**
 * Server-rendered storefront page helper: install/maintenance gating, headers, customer session,
 * CSRF meta token and layout rendering. Authenticated data and all mutations go through the JSON API
 * (assets/js/api-client.js); pages only render public, SEO-relevant content via the service layer.
 */
final class Page
{
    public static ?array $customer = null;
    public static bool $firebase = false;

    /** @param array{auth?:bool,firebase?:bool} $opts */
    public static function start(array $opts = []): void
    {
        ErrorHandler::setRenderer(static function (\Throwable $e): void {
            if (!headers_sent()) {
                http_response_code(500);
            }
            self::render('store/error', ['title' => 'Something went wrong', 'message' => 'Please try again later.', 'reference' => Request::id()]);
        });
        if (!Config::isInstalled()) {
            if (is_file(MF_ROOT . '/install/index.php') && Config::baseUrl() === '') {
                header('Location: install/index.php', true, 302);
                exit;
            }
            http_response_code(503);
            echo 'The store is not installed yet.';
            exit;
        }
        self::$firebase = !empty($opts['firebase']) && Settings::get('otp_mode') === 'firebase';
        SecurityHeaders::send(false, self::$firebase);
        header('Cache-Control: private, no-cache');
        if (Settings::bool('maintenance_mode') && !self::isAdmin()) {
            http_response_code(503);
            header('Retry-After: 1800');
            self::render('store/maintenance', ['title' => 'Under maintenance']);
            exit;
        }
        Session::start(Session::CUSTOMER);
        Csrf::token();
        self::$customer = Auth::sessionCustomer();
        if (!empty($opts['auth'])) {
            if (!Settings::bool('customer_panel_enabled', true)) {
                http_response_code(503);
                self::render('store/error', ['title' => 'Temporarily unavailable', 'message' => 'Customer accounts are temporarily disabled.', 'reference' => Request::id()]);
                exit;
            }
            if (self::$customer === null) {
                Url::redirect('login.php?next=' . rawurlencode(Url::currentRelative()));
            }
        }
    }

    private static function isAdmin(): bool
    {
        if (!Session::cookiePresent(Session::ADMIN)) {
            return false;
        }
        try {
            $admin = AdminAuth::current();
            Session::start(Session::CUSTOMER);
            return $admin !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function render(string $view, array $vars = []): void
    {
        $vars['customer'] = $vars['customer'] ?? self::$customer;
        $vars['siteName'] = Settings::get('site_name', 'ManasFresh');
        $vars['firebase'] = self::$firebase;
        extract($vars, EXTR_SKIP);
        $__view = MF_ROOT . '/includes/views/' . $view . '.php';
        ob_start();
        require $__view;
        $content = (string) ob_get_clean();
        require MF_ROOT . '/includes/views/store/layout.php';
    }

    public static function notFound(string $message = 'The page you are looking for does not exist.'): never
    {
        http_response_code(404);
        self::render('store/error', ['title' => 'Not found', 'message' => $message, 'reference' => null]);
        exit;
    }

    /** Reads a positive integer query parameter or renders 404. */
    public static function idParam(string $name = 'id'): int
    {
        $v = $_GET[$name] ?? null;
        if (!is_string($v) || !preg_match('/^[1-9]\d{0,18}$/', $v)) {
            self::notFound();
        }
        return (int) $v;
    }

    public static function apiError(ApiException $e): never
    {
        http_response_code($e->status);
        self::render('store/error', ['title' => 'Unable to continue', 'message' => $e->getMessage(), 'reference' => null]);
        exit;
    }
}
