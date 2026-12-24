<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Controller\Adminhtml\Cache;

use KramKit\PageSpeedOptimizer\Model\Cache\Cloudflare;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

class Purge extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PageSpeedOptimizer::purge';

    public function __construct(
        Action\Context $context,
        private readonly Validator $formKey,
        private readonly StoreManagerInterface $stores,
        private readonly Cloudflare $cloudflare
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $value = $request->getPostValue('store');
        $storeId = is_scalar($value) ? (int)$value : 0;
        $path = $request->getPostValue('path');
        $confirmed = $request->getPostValue('confirm') === '1';
        $success = false;
        try {
            if ($storeId > 0 && is_string($path) && $confirmed && $this->formKey->validate($request)) {
                $store = $this->stores->getStore($storeId);
                $success = $store instanceof Store && $this->cloudflare->purge($store, $path, true);
            }
        } catch (\Throwable) {
            // Exception details could contain credential or API response data.
        }
        if ($success) {
            $this->messageManager->addSuccessMessage(__('Cloudflare accepted the purge for the selected page.'));
        } else {
            $this->messageManager->addErrorMessage(__('Cloudflare did not confirm the purge. Check the selected path, confirmation and zone token settings.'));
        }
        return $this->resultRedirectFactory->create()->setPath('kkspeed/desk/index', ['store' => $storeId, 'panel' => 'cache']);
    }
}
