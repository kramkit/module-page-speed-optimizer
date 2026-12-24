<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use Magento\Framework\App\CacheInterface;

class State
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    public function load(int $storeId, string $kind, string $path = ''): array
    {
        $data = json_decode((string)$this->cache->load($this->key($storeId, $kind, $path)), true);
        return is_array($data) ? $data : [];
    }

    public function save(int $storeId, string $kind, array $data, string $path = '', int $lifetime = 604800): void
    {
        $this->cache->save(json_encode($data, JSON_THROW_ON_ERROR), $this->key($storeId, $kind, $path), [], $lifetime);
    }

    private function key(int $storeId, string $kind, string $path): string
    {
        return 'KK_SPEED_CACHE_' . $storeId . '_' . strtoupper($kind) . '_' . hash('sha256', $path);
    }
}
