<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\Store\Model\StoreManagerInterface;

class ObserveLayout implements ObserverInterface
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly State $state
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $action = $observer->getEvent()->getFullActionName();
            if (!is_string($action) || !isset(Config::ACTIONS[$action])) {
                return;
            }
            $store = (int)$this->stores->getStore()->getId();
            $layout = $observer->getEvent()->getLayout();
            if (!$store || !$this->config->flag('cache/diagnostics', $store) || !$layout instanceof LayoutInterface) {
                return;
            }
            $current = $this->state->load($store, 'layout', $action);
            if (($current['time'] ?? 0) > time() - 300) {
                return;
            }
            $blocks = [];
            $xml = $layout->getUpdate()->asSimplexml();
            foreach ($xml->xpath('//block[@cacheable="false"]') ?: [] as $node) {
                $name = $node->getBlockName();
                if (is_string($name) && preg_match('/\A[\w.-]{1,160}\z/', $name) && $layout->hasElement($name)) {
                    $blocks[$name] = $name;
                }
                if (count($blocks) === 20) {
                    break;
                }
            }
            $this->state->save($store, 'layout', ['time' => time(), 'blocks' => array_values($blocks)], $action, 86400);
        } catch (\Throwable) {
            // Missing diagnostics must never prevent layout rendering.
        }
    }
}
