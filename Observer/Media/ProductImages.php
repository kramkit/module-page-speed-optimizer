<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Observer\Media;

use KramKit\PageSpeedOptimizer\Model\Media\Interest;
use Magento\Catalog\Model\Product;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class ProductImages implements ObserverInterface
{
    public function __construct(
        private readonly Interest $interest,
        private readonly StoreManagerInterface $stores,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(Observer $observer): void
    {
        $product = $observer->getEvent()->getData('product');
        if (!$product instanceof Product) {
            return;
        }
        try {
            $paths = [];
            $gallery = $product->getData('media_gallery');
            if (is_array($gallery['images'] ?? null)) {
                foreach ($gallery['images'] as $image) {
                    if (is_string($image['file'] ?? null) && empty($image['removed'])) {
                        $paths[] = 'catalog/product/' . ltrim($image['file'], '/');
                    }
                    if (count($paths) >= 12) {
                        break;
                    }
                }
            }
            if ($paths === []) {
                return;
            }
            $allowed = array_map('intval', $product->getStoreIds());
            foreach ($this->stores->getStores() as $store) {
                if (in_array((int) $store->getId(), $allowed, true) && $store->getIsActive()) {
                    $this->interest->recordUpload((int) $store->getId(), $paths);
                }
            }
        } catch (Throwable $exception) {
            $this->logger->warning('Media upload priority could not be recorded.', ['exception' => $exception]);
        }
    }
}
