<?php

declare(strict_types=1);

namespace ManasFresh\Http;

use ManasFresh\Core\ApiException;
use ManasFresh\Core\Auth;
use ManasFresh\Core\Config;
use ManasFresh\Core\Csrf;
use ManasFresh\Core\ErrorHandler;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Request;
use ManasFresh\Core\SecurityHeaders;
use ManasFresh\Core\Settings;
use ManasFresh\Services\IdempotencyService;

/**
 * JSON API runner. Enforces method, content type, maintenance mode, auth mode, CSRF for cookie sessions,
 * idempotency and the response envelope {success, message, data, error_code}.
 */
final class Api
{
    /**
     * @param string[] $methods
     * @param array{multipart?:bool,maintenance_exempt?:bool,idempotent?:string,auth_by_method?:array<string,string>} $options
     * @param callable(ApiContext):ApiResult $handler
     */
    public static function run(array $methods, string $auth, callable $handler, array $options = []): never
    {
        SecurityHeaders::send(true);
        ErrorHandler::setRenderer(static function (\Throwable $e): void {
            self::send(500, false, 'Something went wrong. Please try again. Reference: ' . Request::id(), null, 'INTERNAL_ERROR');
        });
        try {
            $result = self::dispatch($methods, $auth, $handler, $options);
            self::send($result->status, true, $result->message, $result->data, null);
        } catch (ApiException $e) {
            if ($e->status === 405) {
                header('Allow: ' . implode(', ', $methods));
            }
            if ($e->status === 429) {
                header('Retry-After: 60');
            }
            self::send($e->status, false, $e->getMessage(), null, $e->errorCode, $e->fieldErrors);
        } catch (\Throwable $e) {
            Logger::error('api_exception', [
                'type' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine(),
                'path' => $_SERVER['SCRIPT_NAME'] ?? '', 'trace' => substr($e->getTraceAsString(), 0, 3000),
            ]);
            self::send(500, false, 'Something went wrong. Please try again. Reference: ' . Request::id(), null, 'INTERNAL_ERROR');
        }
        exit;
    }

    private static function dispatch(array $methods, string $auth, callable $handler, array $options): ApiResult
    {
        $method = Request::method();
        if ($method === 'OPTIONS' || !in_array($method, $methods, true)) {
            throw new ApiException(405, 'METHOD_NOT_ALLOWED', 'Method not allowed.');
        }
        if (!Config::isInstalled()) {
            throw new ApiException(503, 'NOT_INSTALLED', 'The store is not installed yet.');
        }
        $isMutation = in_array($method, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
        $ct = Request::contentType();
        $multipart = !empty($options['multipart']);
        $body = [];
        if ($isMutation) {
            if ($multipart) {
                if ($ct !== 'multipart/form-data') {
                    throw new ApiException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Send this request as multipart/form-data.');
                }
                $body = $_POST;
                if ($body === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && $_FILES === []) {
                    throw new ApiException(413, 'PAYLOAD_TOO_LARGE', 'The upload is too large.');
                }
            } else {
                $len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
                if ($len > 0 || $ct !== '') {
                    if ($ct !== 'application/json') {
                        throw new ApiException(415, 'UNSUPPORTED_MEDIA_TYPE', 'Send JSON with Content-Type: application/json.');
                    }
                    $json = Request::json();
                    if ($json === null) {
                        throw new ApiException(400, 'INVALID_JSON', 'The request body must be a JSON object.');
                    }
                    $body = $json;
                }
            }
        }

        $maintenance = Settings::bool('maintenance_mode');
        if ($maintenance && empty($options['maintenance_exempt'])) {
            throw new ApiException(503, 'MAINTENANCE_MODE', 'The store is under maintenance. Please try again soon.');
        }
        if (!Settings::bool('customer_panel_enabled', true) && $auth !== Auth::PUBLIC) {
            throw new ApiException(503, 'CUSTOMER_PANEL_DISABLED', 'Customer accounts are temporarily disabled.');
        }

        $mode = $options['auth_by_method'][$method] ?? $auth;
        $actor = Auth::resolve($mode);
        if ($actor !== null && $actor['via'] === 'session' && $isMutation) {
            Csrf::require();
        }
        $ctx = new ApiContext($method, $_GET, $body, $actor);

        if (!empty($options['idempotent']) && $isMutation) {
            if ($actor === null) {
                throw ApiException::unauthorized();
            }
            $keyHash = IdempotencyService::validateKey(Request::header('Idempotency-Key'));
            $ctx->idempotencyKeyHash = $keyHash;
            $payload = $body;
            foreach ($_FILES as $field => $f) {
                $payload['__file_' . $field] = is_array($f) && isset($f['tmp_name']) && is_string($f['tmp_name']) && is_file($f['tmp_name'])
                    ? hash_file('sha256', $f['tmp_name']) : null;
            }
            $requestHash = IdempotencyService::requestHash($options['idempotent'], $payload);
            $out = IdempotencyService::run((int) $actor['user']['id'], $options['idempotent'], $keyHash, $requestHash, static function () use ($handler, $ctx): array {
                $r = $handler($ctx);
                return ['status' => $r->status, 'message' => $r->message, 'data' => $r->data, 'resource_type' => $r->resourceType, 'resource_id' => $r->resourceId];
            });
            if ($out['replayed']) {
                header('Idempotent-Replayed: true');
            }
            return new ApiResult($out['data'], $out['message'], $out['status']);
        }
        return $handler($ctx);
    }

    public static function send(int $status, bool $success, string $message, mixed $data, ?string $errorCode, array $fieldErrors = []): void
    {
        if (!headers_sent()) {
            http_response_code($status === 204 ? 200 : $status);
            header('Content-Type: application/json; charset=UTF-8');
        }
        $payload = [
            'success' => $success,
            'message' => $message,
            'data' => $success ? $data : null,
            'error_code' => $success ? null : $errorCode,
        ];
        if (!$success && $fieldErrors !== []) {
            $payload['errors'] = $fieldErrors; // documented extension for field-level validation messages
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Standard pagination parameters (default 20, max 100). */
    public static function pagination(array $query): array
    {
        $errors = [];
        $page = $query['page'] ?? 1;
        $size = $query['page_size'] ?? 20;
        if (!is_scalar($page) || !preg_match('/^\d{1,6}$/', (string) $page) || (int) $page < 1) {
            $errors['page'] = 'Page must be a positive whole number.';
        }
        if (!is_scalar($size) || !preg_match('/^\d{1,3}$/', (string) $size) || (int) $size < 1 || (int) $size > 100) {
            $errors['page_size'] = 'Page size must be between 1 and 100.';
        }
        if ($errors !== []) {
            throw ApiException::validation($errors);
        }
        return [(int) $page, (int) $size];
    }

    /** Rejects query parameters outside the allowlist. */
    public static function allowQuery(array $query, array $allowed): void
    {
        $bad = array_diff(array_keys($query), $allowed);
        if ($bad !== []) {
            $errs = [];
            foreach ($bad as $b) {
                $errs[(string) $b] = 'Unknown parameter.';
            }
            throw ApiException::validation($errs, 'Unknown query parameter.');
        }
    }
}
