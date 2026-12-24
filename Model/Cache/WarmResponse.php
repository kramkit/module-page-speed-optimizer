<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

class WarmResponse
{
    public static function summarize(array $response, array $previous = []): array
    {
        $code = $response['code'];
        $headers = $response['headers'];
        $html = preg_match('/\A(?:text\/html|application\/xhtml\+xml)(?:;|\z)/i', $headers['content-type'] ?? '');
        $outcome = match (true) {
            $response['error'] => 'request-error',
            $code >= 300 && $code < 400 => 'redirect',
            $code === 429 => 'rate-limited',
            $code !== 200 => 'http-error',
            !$html => 'non-html',
            default => 'html'
        };
        $encoding = match (strtolower($headers['content-encoding'] ?? '')) {
            'br' => 'Brotli',
            'gzip', 'x-gzip' => 'Gzip',
            '', 'identity' => 'Identity',
            default => 'Other'
        };
        $provider = [];
        foreach (['Magento' => 'x-magento-cache-debug', 'Cloudflare' => 'cf-cache-status', 'Proxy' => 'x-cache'] as $label => $name) {
            $value = strtoupper($headers[$name] ?? '');
            if (in_array($value, ['HIT', 'MISS', 'UNCACHEABLE', 'BYPASS', 'DYNAMIC', 'EXPIRED', 'STALE', 'REVALIDATED', 'UPDATING'], true)) {
                $provider[$label] = $value;
            }
        }
        $age = $headers['age'] ?? '';
        $miss = $outcome === 'html' && ($provider['Magento'] ?? '') === 'MISS';
        return [
            'time' => time(), 'http' => $code, 'outcome' => $outcome,
            'encoding' => $outcome === 'html' ? $encoding : '', 'providers' => $provider,
            'age' => ctype_digit($age) ? (int)$age : null,
            'vary_cookie' => $outcome === 'html' && ($response['vary_cookie'] ?? false) === true,
            'misses' => $miss ? min(999, 1 + (int)($previous['misses'] ?? 0)) : 0
        ];
    }
}
