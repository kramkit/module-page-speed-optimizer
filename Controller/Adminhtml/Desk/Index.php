<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Controller\Adminhtml\Desk;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PageSpeedOptimizer::view';

    public function __construct(Action\Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu('KramKit_PageSpeedOptimizer::desk');
        $page->getConfig()->getTitle()->prepend(__('KramKit Performance Center'));
        return $page;
    }
}
