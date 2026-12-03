<?php

declare(strict_types=1);

namespace ManasFresh\Tests\Support;

/** Minimal curl client with a cookie jar, used by HTTP tests. */
final class HttpClient
{
    private string $jar;

    public function __construct(public string $base)
    {
        $this->base = rtrim($base, '/');
        $this->jar = tempnam(sys_get_temp_dir(), 'mfjar');
    }

    public function __destruct()
    {
        @unlink($this->jar);
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:?array} */
    public function request(string $method, string $path, array $opts = []): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->base . '/' . ltrim($path, '/');
        if (!empty($opts['query'])) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($opts['query']);
        }
        $headers = $opts['headers'] ?? [];
        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $respHeaders[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($line);
            },
        ]);
        if (array_key_exists('json', $opts)) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json']));
        } elseif (isset($opts['multipart'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['multipart']);
        } elseif (isset($opts['raw'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['raw']);
        }
        if (!empty($opts['no_cookies'])) {
            curl_setopt($ch, CURLOPT_COOKIEFILE, '');
            curl_setopt($ch, CURLOPT_COOKIEJAR, '');
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $json = json_decode($body, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $body, 'json' => is_array($json) ? $json : null];
    }

    public function get(string $path, array $opts = []): array
    {
        return $this->request('GET', $path, $opts);
    }

    public function post(string $path, array $opts = []): array
    {
        return $this->request('POST', $path, $opts);
    }

    /** Fetches a storefront page and returns its CSRF meta token. */
    public function csrfFrom(string $path = 'login.php'): string
    {
        $r = $this->get($path);
        if (!preg_match('/<meta name="mf-csrf" content="([a-f0-9]{64})"/', $r['body'], $m)) {
            throw new \RuntimeException('No CSRF meta on ' . $path . ' (HTTP ' . $r['status'] . ')');
        }
        return $m[1];
    }
}
