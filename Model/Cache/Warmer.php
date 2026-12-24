<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Magento\Store\Model\Store;

class Warmer
{
    public const MAX_REQUESTS = 20;
    public const MAX_SECONDS = 20;
    public const LOCK = 'kramkit_speed_warm';
    private const RETRY_INTERVAL = 7200;

    public function __construct(
        private readonly Config $config,
        private readonly PageCacheConfig $pageCache,
        private readonly PublicPaths $paths,
        private readonly PublicHttp $http,
        private readonly State $state,
        private readonly LockManagerInterface $lock
    ) {
    }

    public function maximum(int $storeId): int
    {
        $limit = (int)$this->config->value('cache/limit', $storeId);
        return $limit > 0 ? min($limit, self::MAX_REQUESTS) : 5;
    }

    public function run(Store $store, ?int $limit = null): array
    {
        if (!$this->lock->lock(self::LOCK, 0)) {
            return ['state' => 'busy', 'rows' => []];
        }
        try {
            return $this->runLocked($store, $limit ?? self::MAX_REQUESTS, microtime(true) + self::MAX_SECONDS);
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }

    /** The caller must hold the shared warm lock. The maximum applies across both cron and manual runs. */
    public function runLocked(Store $store, int $limit, float $deadline): array
    {
        $id = (int)$store->getId();
        $rows = [];
        if ($id < 1 || !$store->getIsActive() || !$this->config->flag('cache/enabled', $id) || !$this->pageCache->isEnabled()) {
            return ['state' => 'disabled', 'rows' => $rows];
        }
        if (($this->state->load($id, 'cooldown')['until'] ?? 0) > time()) {
            return ['state' => 'cooldown', 'rows' => $rows];
        }
        $paths = $this->queue($id);
        $base = $this->paths->base($store);
        if ($base === null || !$paths) {
            return ['state' => 'unconfigured', 'rows' => $rows];
        }
        if (microtime(true) >= $deadline) {
            return ['state' => 'time-limit', 'rows' => $rows];
        }
        $address = $this->http->resolve((string)parse_url($base, PHP_URL_HOST));
        if ($address === null) {
            return ['state' => 'host-unavailable', 'rows' => $rows];
        }
        $state = 'finished';
        foreach (array_slice($paths, 0, max(0, min($this->maximum($id), $limit))) as $path) {
            $remaining = (int)(($deadline - microtime(true)) * 1000);
            if ($remaining < 100) {
                $state = 'time-limit';
                break;
            }
            $response = $this->http->send($base . $path, $address, $remaining);
            $summary = WarmResponse::summarize($response, $this->state->load($id, 'warm', $path));
            $rows[$path] = $summary;
            $this->state->save($id, 'warm', $summary, $path);
            if ($summary['http'] === 429 || $summary['http'] === 503 || isset($response['headers']['retry-after'])) {
                $delay = $response['headers']['retry-after'] ?? '';
                $wait = ctype_digit($delay) ? min(86400, (int)$delay) : 0;
                if (!$wait && $delay !== '') {
                    $wait = min(86400, max(0, (int)strtotime($delay) - time()));
                }
                $wait = max(900, $wait);
                $this->state->save($id, 'cooldown', ['until' => time() + $wait], '', $wait);
                $state = 'cooldown';
                break;
            }
        }
        return compact('state', 'rows');
    }

    public function status(int $storeId): array
    {
        $rows = [];
        foreach ($this->paths->approved($storeId) as $path) {
            $rows[$path] = $this->state->load($storeId, 'warm', $path);
        }
        return $rows;
    }

    private function queue(int $storeId): array
    {
        $popular = $this->config->flag('cache/popularity', $storeId);
        $hour = intdiv(time(), 3600);
        $paths = $this->status($storeId);
        $order = [];
        foreach ($paths as $path => $result) {
            $score = 0;
            if ($popular) {
                foreach ($this->state->load($storeId, 'traffic', $path) as $bucket => $count) {
                    if (is_int($bucket) && $bucket > $hour - 24 && $bucket <= $hour) {
                        $score += (int)$count;
                    }
                }
            }
            $timestamp = (int)($result['time'] ?? 0);
            $order[$path] = [intdiv($timestamp, self::RETRY_INTERVAL), -$score, $timestamp];
        }
        asort($order);
        return array_keys($order);
    }
}
