<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class ObserveTraffic implements ObserverInterface
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly PublicPaths $paths,
        private readonly State $state
    ) {
    }

    public function execute(Observer $observer): void
    {
        try {
            $request = $observer->getEvent()->getRequest();
            $response = $observer->getEvent()->getResponse();
            if (!$request instanceof Http || !$response instanceof HttpResponse || !$request->isGet()
                || $response->getHttpResponseCode() !== 200 || $request->getHeader('Authorization')
                || $request->getHeader('User-Agent') === PublicHttp::USER_AGENT || mt_rand(1, 16) !== 1
            ) {
                return;
            }
            $contentType = $response->getHeader('Content-Type');
            if (!$contentType || !str_starts_with(strtolower($contentType->getFieldValue()), 'text/html')) {
                return;
            }
            $store = $this->stores->getStore();
            $id = (int)$store->getId();
            if (!$store instanceof Store || $id < 1 || !$this->config->flag('cache/popularity', $id)) {
                return;
            }
            $path = $this->paths->observedPath($store, (string)$request->getRequestUri());
            if ($path === null || !in_array($path, $this->paths->approved($id), true)) {
                return;
            }
            $this->count($id, $path);
        } catch (\Throwable) {
            // Traffic estimates are best effort and must never disrupt storefront responses.
        }
    }

    private function count(int $storeId, string $path): void
    {
        $hour = intdiv(time(), 3600);
        $buckets = $this->state->load($storeId, 'traffic', $path);
        foreach ($buckets as $key => $count) {
            if ($key <= $hour - 24 || $key > $hour) {
                unset($buckets[$key]);
            }
        }
        $buckets[$hour] = min(100000, (int)($buckets[$hour] ?? 0) + 1);
        $this->state->save($storeId, 'traffic', $buckets, $path, 86400);
    }
}
