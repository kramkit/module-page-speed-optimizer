<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Controller\Adminhtml\Library;

use KramKit\PageSpeedOptimizer\Model\Media\Cleanup as MediaCleanup;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;

class Cleanup extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PageSpeedOptimizer::cleanup';

    public function __construct(Action\Context $context, private readonly MediaCleanup $cleanup)
    {
        parent::__construct($context);
    }

    public function execute(): Redirect
    {
        $dryRun = $this->getRequest()->getParam('dry_run') !== '0';
        $stats = $this->cleanup->run(100, $dryRun);
        if ($stats['locked']) {
            $this->messageManager->addWarningMessage(__('Another media worker currently holds the lock.'));
        } elseif ($stats['errors']) {
            $this->messageManager->addErrorMessage(__('Cleanup reported %1 errors.', $stats['errors']));
        } elseif ($dryRun) {
            $this->messageManager->addSuccessMessage(__(
                'Cleanup preview inspected %1 records. %2 records are stale and %3 variants totaling %4 bytes are eligible.',
                $stats['visited'],
                $stats['stale'],
                $stats['eligible'],
                number_format($stats['eligible_bytes'])
            ));
        } else {
            $this->messageManager->addSuccessMessage(__(
                'Cleanup inspected %1 records and removed %2 variants.',
                $stats['visited'],
                $stats['deleted']
            ));
        }

        return $this->resultRedirectFactory->create()->setPath('kkspeed/desk/index', [
            'store' => (int) $this->getRequest()->getParam('store'),
            'panel' => 'media',
            '_fragment' => 'kkso-image-library',
        ]);
    }
}
