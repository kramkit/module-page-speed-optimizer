<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Block\Adminhtml;

use KramKit\PageSpeedOptimizer\Model\Cache\Cloudflare;
use KramKit\PageSpeedOptimizer\Model\Cache\Diagnostics;
use KramKit\PageSpeedOptimizer\Model\Cache\PublicPaths;
use KramKit\PageSpeedOptimizer\Model\Cache\Warmer;
use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Backend\Block\Template;
use Magento\Framework\AuthorizationInterface;

class Cache extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly AuthorizationInterface $access,
        private readonly Config $config,
        private readonly Diagnostics $diagnostics,
        private readonly PublicPaths $paths,
        private readonly Warmer $warmer,
        private readonly Cloudflare $cloudflare,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function snapshot(): ?array
    {
        $store = (int)$this->getData('store_id');
        $canWarm = $this->access->isAllowed('KramKit_PageSpeedOptimizer::cache');
        $canPurge = $this->access->isAllowed('KramKit_PageSpeedOptimizer::purge') && $this->cloudflare->enabled($store);
        if ($store < 1 || (!$canWarm && !$canPurge)) {
            return null;
        }
        $paths = [];
        $rows = [];
        $status = null;
        try {
            $paths = $this->paths->approved($store);
            if ($canWarm) {
                $rows = $this->warmer->status($store);
                $status = $this->diagnostics->snapshot($store);
            }
        } catch (\Throwable) {
            // A cache backend fault must leave the rest of the desk available.
        }
        $enabled = $this->config->flag('cache/enabled', $store);
        $scheduled = $enabled && $this->config->flag('cache/schedule', $store);
        return compact('store', 'canWarm', 'canPurge', 'enabled', 'scheduled', 'paths', 'rows', 'status');
    }
}
