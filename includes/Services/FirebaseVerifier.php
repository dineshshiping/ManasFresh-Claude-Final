<?php

declare(strict_types=1);

namespace ManasFresh\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use ManasFresh\Core\ApiException;
use ManasFresh\Core\Config;
use ManasFresh\Core\Logger;
use ManasFresh\Core\Phone;
use ManasFresh\Core\Settings;

/**
 * Verifies Firebase Authentication ID tokens server-side using the pinned firebase/php-jwt dependency.
 * Checks RS256 signature against Google's securetoken certificates (cached per Cache-Control max-age),
 * issuer, audience, expiry, issued-at, auth_time, subject and the verified phone_number claim.
 */
final class FirebaseVerifier
{
    public const CERT_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';
    private const LEEWAY = 60;

    /** @return array{phone:string,uid:string} */
    public static function verify(string $idToken): array
    {
        if (!class_exists(JWT::class)) {
            Logger::critical('firebase_dependency_missing');
            throw new ApiException(503, 'OTP_UNAVAILABLE', 'Phone verification is temporarily unavailable.');
        }
        $projectId = trim((string) Settings::get('firebase_project_id', ''));
        if ($projectId === '' || OtpService::mode() !== 'firebase') {
            throw new ApiException(422, 'FIREBASE_DISABLED', 'Firebase sign-in is not enabled for this store.');
        }
        if (strlen($idToken) > 4096 || substr_count($idToken, '.') !== 2) {
            throw ApiException::unauthorized('The sign-in token is invalid.', 'FIREBASE_TOKEN_INVALID');
        }
        $headerJson = base64_decode(strtr(explode('.', $idToken)[0], '-_', '+/'), true);
        $header = $headerJson !== false ? json_decode($headerJson, true) : null;
        if (!is_array($header) || ($header['alg'] ?? '') !== 'RS256' || !is_string($header['kid'] ?? null)) {
            throw ApiException::unauthorized('The sign-in token is invalid.', 'FIREBASE_TOKEN_INVALID');
        }
        $certs = self::certificates();
        if (!isset($certs[$header['kid']])) {
            $certs = self::certificates(true);
        }
        $keys = [];
        foreach ($certs as $kid => $pem) {
            $keys[$kid] = new Key($pem, 'RS256');
        }
        try {
            JWT::$leeway = self::LEEWAY;
            $claims = (array) JWT::decode($idToken, $keys);
        } catch (\Throwable $e) {
            Logger::warning('firebase_token_rejected', ['reason' => get_class($e) . ': ' . $e->getMessage()]);
            throw ApiException::unauthorized('The sign-in token is invalid or expired.', 'FIREBASE_TOKEN_INVALID');
        }
        $now = time();
        $checks = [
            'iss' => ($claims['iss'] ?? null) === 'https://securetoken.google.com/' . $projectId,
            'aud' => ($claims['aud'] ?? null) === $projectId,
            'exp' => isset($claims['exp']) && (int) $claims['exp'] > $now - self::LEEWAY,
            'iat' => isset($claims['iat']) && (int) $claims['iat'] <= $now + self::LEEWAY,
            'auth_time' => isset($claims['auth_time']) && (int) $claims['auth_time'] <= $now + self::LEEWAY
                && (int) $claims['auth_time'] > $now - 3600,
            'sub' => is_string($claims['sub'] ?? null) && $claims['sub'] !== '' && strlen($claims['sub']) <= 128,
            'phone' => is_string($claims['phone_number'] ?? null) && Phone::isE164($claims['phone_number']),
        ];
        foreach ($checks as $name => $ok) {
            if (!$ok) {
                Logger::warning('firebase_token_rejected', ['failed_check' => $name]);
                throw ApiException::unauthorized('The sign-in token is invalid or expired.', 'FIREBASE_TOKEN_INVALID');
            }
        }
        $phone = Phone::normalize($claims['phone_number']);
        if ($phone === null || strlen($phone) > 16) {
            throw ApiException::unauthorized('The verified phone number is not supported.', 'FIREBASE_TOKEN_INVALID');
        }
        return ['phone' => $phone, 'uid' => (string) $claims['sub']];
    }

    /** @return array<string,string> kid => PEM certificate */
    private static function certificates(bool $forceRefresh = false): array
    {
        $cacheFile = Config::cacheDir() . '/firebase-certs.json';
        if (!$forceRefresh && is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && ($cached['expires_at'] ?? 0) > time() && is_array($cached['certs'] ?? null)) {
                return $cached['certs'];
            }
        }
        if (!function_exists('curl_init')) {
            throw new ApiException(503, 'OTP_UNAVAILABLE', 'Phone verification is temporarily unavailable.');
        }
        $headers = [];
        $ch = curl_init(self::CERT_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $certs = is_string($body) ? json_decode($body, true) : null;
        if ($status !== 200 || !is_array($certs) || $certs === []) {
            Logger::error('firebase_cert_fetch_failed', ['status' => $status]);
            throw new ApiException(503, 'OTP_UNAVAILABLE', 'Phone verification is temporarily unavailable.');
        }
        $maxAge = 3600;
        if (preg_match('/max-age=(\d+)/', $headers['cache-control'] ?? '', $m)) {
            $maxAge = min(86400, max(60, (int) $m[1]));
        }
        $dir = dirname($cacheFile);
        if (is_dir($dir) || @mkdir($dir, 0750, true)) {
            $tmp = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode(['expires_at' => time() + $maxAge, 'certs' => $certs])) !== false) {
                @chmod($tmp, 0640);
                @rename($tmp, $cacheFile);
            }
        }
        return $certs;
    }
}
