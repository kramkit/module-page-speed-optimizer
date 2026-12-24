<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

class PublicHttp
{
    public const USER_AGENT = 'KramKit-CacheWarmer/1.0';
    private const HEADERS = [
        'x-magento-cache-debug', 'cf-cache-status', 'x-cache', 'age', 'content-type',
        'content-encoding', 'cache-control', 'retry-after'
    ];

    public static function validHost(string $host): bool
    {
        return strlen($host) <= 253 && (bool)preg_match(
            '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\z/',
            $host
        ) && !preg_match('/\.(?:localhost|local|lan|internal|test|invalid|example|onion|linklocal)\z/', $host);
    }

    /** @param string[] $addresses */
    public static function publicAddress(array $addresses): ?string
    {
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || (!str_contains($address, ':') && (int)strtok($address, '.') >= 224)
                || (str_contains($address, ':') && !preg_match('/\A[23][a-f0-9]{3}:/i', $address))
                || preg_match('/\A2002:/i', $address)
            ) {
                return null;
            }
        }
        return $addresses[0] ?? null;
    }

    public function resolve(string $host): ?string
    {
        if (!self::validHost($host)) {
            return null;
        }
        $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }
        return self::publicAddress($addresses);
    }

    /** @return array{code:int, headers:array<string,string>, body:string, error:bool, vary_cookie?:bool} */
    public function send(string $url, string $address, int $timeoutMs, ?string $payload = null, ?string $token = null): array
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        $error = ['code' => 0, 'headers' => [], 'body' => '', 'error' => true];
        if (($parts['scheme'] ?? '') !== 'https' || !self::validHost($host)
            || ($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || self::publicAddress([$address]) === null
            || ($payload !== null && ($host !== 'api.cloudflare.com' || !is_string($token)
                || !preg_match('/\A[A-Za-z0-9_-]{20,128}\z/', $token)))
        ) {
            return $error;
        }
        $curl = curl_init($url);
        if ($curl === false) {
            return $error;
        }
        $headers = [];
        $varyCookie = false;
        $headerBytes = 0;
        $bodyBytes = 0;
        $body = '';
        $pin = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $options = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROXY => '',
            CURLOPT_RESOLVE => [$host . ':443:' . $pin],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => max(1, min(5000, $timeoutMs)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, min(1750, $timeoutMs)),
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => $payload === null
                ? ['Accept: text/html', 'Accept-Encoding: br, gzip']
                : ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers, &$headerBytes, &$varyCookie): int {
                $length = strlen($line);
                $headerBytes += $length;
                if ($headerBytes > 32768) {
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                    $varyCookie = false;
                }
                if (preg_match('/^Set-Cookie:\s*X-Magento-Vary=/i', $line)) {
                    // Keep only the signal. Never retain or replay the cookie.
                    $varyCookie = true;
                    return $length;
                }
                $parts = explode(':', $line, 2);
                $name = strtolower($parts[0]);
                if (isset($parts[1]) && in_array($name, self::HEADERS, true)) {
                    $value = trim($parts[1]);
                    $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use ($payload, &$body, &$bodyBytes): int {
                $length = strlen($bytes);
                $bodyBytes += $length;
                if ($bodyBytes > ($payload === null ? 4194304 : 65536)) {
                    return 0;
                }
                if ($payload !== null) {
                    $body .= $bytes;
                }
                return $length;
            }
        ];
        if ($payload !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $payload;
        }
        try {
            if (!curl_setopt_array($curl, $options)) {
                return $error;
            }
            $ok = curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            return [
                'code' => $code, 'headers' => $headers, 'body' => $body, 'error' => $ok === false,
                'vary_cookie' => $varyCookie
            ];
        } finally {
            unset($curl);
        }
    }
}
