<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Cron;

use KramKit\PageSpeedOptimizer\Model\Cache\State;
use KramKit\PageSpeedOptimizer\Model\Cache\Warmer;
use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Warm
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Warmer $warmer,
        private readonly State $state,
        private readonly LockManagerInterface $lock,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $eligible = [];
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if ($store instanceof Store && $id > 0 && $store->getIsActive()
                && $this->config->flag('cache/enabled', $id) && $this->config->flag('cache/schedule', $id)
            ) {
                $eligible[$id] = $store;
            }
        }
        if (!$eligible || !$this->lock->lock(Warmer::LOCK, 0)) {
            return;
        }
        try {
            $cursor = (int)($this->state->load(0, 'cursor')['store'] ?? 0);
            ksort($eligible, SORT_NUMERIC);
            $after = array_filter($eligible, static fn(int $id): bool => $id > $cursor, ARRAY_FILTER_USE_KEY);
            $ordered = $after + $eligible;
            $remaining = Warmer::MAX_REQUESTS;
            $deadline = microtime(true) + Warmer::MAX_SECONDS;
            foreach (array_slice($ordered, 0, 5, true) as $id => $store) {
                if ($remaining < 1 || microtime(true) >= $deadline) {
                    break;
                }
                try {
                    $result = $this->warmer->runLocked($store, $remaining, $deadline);
                    $remaining -= count($result['rows']);
                } catch (\Throwable) {
                    $this->logger->warning('Storefront cache warming stopped unexpectedly.', ['store' => $id]);
                    break;
                } finally {
                    $this->state->save(0, 'cursor', ['store' => $id]);
                }
            }
        } finally {
            $this->lock->unlock(Warmer::LOCK);
        }
    }
}
