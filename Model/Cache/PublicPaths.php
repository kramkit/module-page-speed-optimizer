<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Area;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Route\ConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;

class PublicPaths
{
    private const MAX_PATHS = 100;
    private const MAX_LIST_BYTES = 64000;
    private const RESERVED = [
        'account', 'admin', 'adminhtml', 'api', 'async', 'cart', 'checkout', 'compare', 'customer',
        'downloadable', 'graphql', 'logout', 'media', 'multishipping', 'oauth', 'payment', 'pub', 'rest',
        'sales', 'search', 'static', 'swagger', 'token', 'unsubscribe', 'wishlist'
    ];

    public function __construct(
        private readonly Config $config,
        private readonly DeploymentConfig $deployment,
        private readonly ConfigInterface $routes
    ) {
    }

    public static function validList(string $value): bool
    {
        return self::parse($value) !== null;
    }

    /** @return string[] */
    public function approved(int $storeId): array
    {
        $paths = self::parse($this->config->value('cache/paths', $storeId));
        $adminFront = strtolower((string)$this->deployment->get('backend/frontName'));
        return array_values(array_filter($paths ?? [], function (string $path) use ($adminFront): bool {
            $segments = explode('/', trim(strtolower(rawurldecode($path)), '/'));
            return ($adminFront === '' || !in_array($adminFront, $segments, true))
                && ($path === '/' || !$this->routes->getRouteByFrontName($segments[0], Area::AREA_FRONTEND));
        }));
    }

    public function base(Store $store): ?string
    {
        $configured = parse_url((string)$store->getConfig(Store::XML_PATH_SECURE_BASE_URL));
        $base = parse_url($store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true));
        if (!$base || strtolower($base['scheme'] ?? '') !== 'https'
            || strtolower($configured['scheme'] ?? '') !== 'https'
            || strcasecmp($configured['host'] ?? '', $base['host'] ?? '') !== 0
            || ($configured['port'] ?? 443) !== 443 || isset($base['user']) || isset($base['pass'])
            || isset($base['query']) || isset($base['fragment']) || ($base['port'] ?? 443) !== 443
            || !PublicHttp::validHost(strtolower($base['host'] ?? ''))
        ) {
            return null;
        }
        $path = self::canonical($base['path'] ?? '/', false);
        if ($path === null) {
            return null;
        }
        $root = self::canonical($configured['path'] ?? '/', false);
        $adminFront = strtolower((string)$this->deployment->get('backend/frontName'));
        $segments = explode('/', trim(strtolower(rawurldecode($path)), '/'));
        if ($root === null || !str_starts_with(rtrim($path, '/') . '/', rtrim($root, '/') . '/')
            || array_intersect($segments, array_diff(self::RESERVED, ['pub']))
            || ($adminFront !== '' && in_array($adminFront, $segments, true))
        ) {
            return null;
        }
        return 'https://' . strtolower($base['host']) . rtrim($path, '/');
    }

    public function observedPath(Store $store, string $uri): ?string
    {
        $base = $this->base($store);
        if ($base === null) {
            return null;
        }
        $prefix = parse_url($base, PHP_URL_PATH) ?? '';
        if (!str_starts_with($uri, $prefix . '/')) {
            return null;
        }
        return self::canonical(substr($uri, strlen($prefix)));
    }

    public static function canonical(string $path, bool $storefront = true): ?string
    {
        if ($path === '/') {
            return '/';
        }
        if (strlen($path) > 512 || !str_starts_with($path, '/') || str_contains($path, '//')
            || preg_match('~%(?![\da-f]{2})~i', $path)
        ) {
            return null;
        }
        $segments = explode('/', trim($path, '/'));
        foreach ($segments as &$segment) {
            $segment = rawurldecode($segment);
            $lower = strtolower($segment);
            if (!preg_match('/\A[\p{L}\p{M}\p{N}_.~-]+\z/u', $segment) || str_starts_with($segment, '.')
                || preg_match('/\.(?:php\d*|phtml|phar)(?:\.|\z)/i', $segment)
                || ($storefront && in_array($lower, self::RESERVED, true))
            ) {
                return null;
            }
            $segment = rawurlencode($segment);
        }
        unset($segment);
        $normalized = '/' . implode('/', $segments) . (str_ends_with($path, '/') ? '/' : '');
        return strlen($normalized) <= 512 ? $normalized : null;
    }

    /** @return string[]|null */
    private static function parse(string $value): ?array
    {
        if (strlen($value) > self::MAX_LIST_BYTES) {
            return null;
        }
        $paths = [];
        foreach (explode("\n", $value) as $line) {
            $line = trim($line, " \t\r");
            if ($line === '') {
                continue;
            }
            $path = self::canonical($line);
            if ($path === null || count($paths) >= self::MAX_PATHS) {
                return null;
            }
            $paths[$path] = $path;
        }
        return array_values($paths);
    }
}
