<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model;

use Magento\Framework\App\CacheInterface;

class Samples
{
    public function __construct(private readonly CacheInterface $cache)
    {
    }

    /** Save only numeric counts for the last render of each page type. */
    public function record(int $store, string $action, string $mode, array $stats, string $state): void
    {
        if (isset(Config::ACTIONS[$action])) {
            $data = ['time' => time(), 'mode' => $mode, 'state' => $state, 'stats' => array_map('intval', $stats)];
            $this->cache->save(json_encode($data, JSON_THROW_ON_ERROR), $this->key($store, $action), [], 86400);
        }
    }

    public function recent(int $store): array
    {
        $samples = [];
        foreach (Config::ACTIONS as $action => $label) {
            $item = json_decode((string)$this->cache->load($this->key($store, $action)), true);
            if (is_array($item) && ($item['time'] ?? 0) > time() - 86400) {
                $samples[$action] = $item;
            }
        }
        return $samples;
    }

    private function key(int $store, string $action): string
    {
        return 'KK_SPEED_SAMPLE_' . $store . '_' . strtoupper($action);
    }
}
