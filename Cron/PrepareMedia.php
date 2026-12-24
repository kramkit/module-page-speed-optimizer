<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Cron;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Media\Batch;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class PrepareMedia
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Batch $batch,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            if (!$store->getIsActive() || !$this->config->flag('media/schedule', $id)
                || !in_array($this->config->value('general/mode', $id), ['preview', 'live'], true)) {
                continue;
            }
            try {
                $this->batch->run($id, max(1, min(100, (int)$this->config->value('media/limit', $id))));
            } catch (\Throwable $error) {
                $this->logger->error('Page speed media batch failed.', ['store' => $id, 'exception' => $error]);
            }
        }
    }
}
