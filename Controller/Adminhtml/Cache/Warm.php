<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Controller\Adminhtml\Cache;

use KramKit\PageSpeedOptimizer\Model\Cache\Warmer;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Warm extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PageSpeedOptimizer::cache';

    public function __construct(
        Action\Context $context,
        private readonly Validator $formKey,
        private readonly StoreManagerInterface $stores,
        private readonly Warmer $warmer
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $value = $request->getPostValue('store');
        $storeId = is_scalar($value) ? (int)$value : 0;
        try {
            if (!$this->formKey->validate($request) || $storeId < 1) {
                throw new \InvalidArgumentException('Invalid store or form key.');
            }
            $store = $this->stores->getStore($storeId);
            if (!$store instanceof Store || !$store->getIsActive()) {
                throw new \InvalidArgumentException('Invalid storefront store view.');
            }
            $result = $this->warmer->run($store);
            $rows = $result['rows'];
            $html = count(array_filter($rows, static fn(array $row): bool => $row['outcome'] === 'html'));
            $message = match ($result['state']) {
                'disabled' => __('Enable the warmer for this store view and enable Magento Full Page Cache.'),
                'unconfigured' => __('Configure a public HTTPS storefront and approved public paths.'),
                'busy' => __('A cache warming batch is already running.'),
                'host-unavailable' => __('The storefront hostname did not resolve to an approved public address.'),
                'cooldown' => __('The storefront requested a pause. Review the saved observations before retrying.'),
                'time-limit' => __('The batch reached its time limit. %1 of %2 attempted paths returned HTML.', $html, count($rows)),
                default => __('%1 of %2 attempted paths returned HTML. Review the cache headers for each path.', $html, count($rows))
            };
            $this->messageManager->addNoticeMessage($message);
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The warmer could not run for the selected store view.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkspeed/desk/index', ['store' => $storeId, 'panel' => 'cache']);
    }
}
