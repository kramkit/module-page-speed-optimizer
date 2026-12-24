<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Block\Adminhtml;

use KramKit\PageSpeedOptimizer\Model\Media\Library as MediaLibrary;
use Magento\Backend\Block\Template;
use Magento\Framework\AuthorizationInterface;

class Library extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly MediaLibrary $library,
        private readonly AuthorizationInterface $access,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function canView(): bool
    {
        return $this->access->isAllowed('KramKit_PageSpeedOptimizer::media');
    }

    public function canClean(): bool
    {
        return $this->access->isAllowed('KramKit_PageSpeedOptimizer::cleanup');
    }

    public function images(): array
    {
        $cursor = $this->getRequest()->getParam('image_cursor', '');
        return $this->library->page($this->storeId(), is_string($cursor) ? $cursor : '');
    }

    public function storeId(): int
    {
        return (int) $this->getData('store_id');
    }
}
