<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\PageCache\Model\Config as PageCacheConfig;

class Diagnostics
{
    public function __construct(
        private readonly Config $config,
        private readonly PageCacheConfig $pageCache,
        private readonly DeploymentConfig $deployment,
        private readonly DirectoryList $directories,
        private readonly State $state
    ) {
    }

    public function snapshot(int $storeId): array
    {
        $application = match ($this->pageCache->getType()) {
            PageCacheConfig::VARNISH => 'varnish',
            PageCacheConfig::BUILT_IN => 'built-in',
            default => 'unknown'
        };
        $frontend = (string)($this->deployment->get('cache/type/full_page') ?: 'page_cache');
        $config = $this->deployment->get('cache/frontend/' . $frontend, []);
        $default = $this->deployment->get('cache/frontend/default', []);
        $backend = (string)($config['backend'] ?? '');
        $remote = $config['backend_options']['remote_backend'] ?? '';
        $redis = stripos($backend . ' ' . $remote, 'redis') !== false;
        $defaultRedis = stripos(($default['backend'] ?? '') . ' ' . ($default['backend_options']['remote_backend'] ?? ''), 'redis') !== false;
        $opcache = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $layout = [];
        if ($this->config->flag('cache/diagnostics', $storeId)) {
            foreach (Config::ACTIONS as $action => $label) {
                $layout[$label] = $this->state->load($storeId, 'layout', $action);
            }
        }
        $disk = null;
        if ($application === 'built-in' && !$redis && ($backend === '' || stripos($backend, 'file') !== false)) {
            $directory = $config['backend_options']['cache_dir'] ?? 'page_cache';
            if (is_string($directory) && preg_match('/\A[a-zA-Z0-9_-]+\z/', $directory)) {
                $disk = $this->disk($this->directories->getPath(DirectoryList::VAR_DIR) . '/' . $directory);
            }
        }
        return [
            'fpc' => $this->pageCache->isEnabled(), 'application' => $application, 'redis' => $redis,
            'default_redis' => $defaultRedis, 'ttl' => (int)$this->pageCache->getTtl(), 'disk' => $disk,
            'opcache' => is_array($opcache) && ($opcache['opcache_enabled'] ?? false)
                ? (int)($opcache['memory_usage']['used_memory'] ?? 0) : null,
            'layout' => $layout
        ];
    }

    /** Scan a bounded portion of a local cache directory without traversing symlinks. */
    private function disk(string $root): ?array
    {
        if (realpath($root) !== $root || !is_readable($root) || !is_dir($root)) {
            return null;
        }
        $bytes = 0;
        $entries = 0;
        $start = microtime(true);
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $entry) {
                if (++$entries > 5000 || microtime(true) - $start > 0.05) {
                    return ['bytes' => $bytes, 'partial' => true];
                }
                if (!$entry->isLink() && $entry->isFile()) {
                    $bytes += $entry->getSize();
                }
            }
        } catch (\RuntimeException) {
            return null;
        }
        return ['bytes' => $bytes, 'partial' => false];
    }
}
