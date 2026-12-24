<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Config;

use Magento\Framework\Data\OptionSourceInterface;

class Mode implements OptionSourceInterface
{
    public function toOptionArray(): array
    {
        return [
            ['value' => 'off', 'label' => __('Off')],
            ['value' => 'preview', 'label' => __('Preview only')],
            ['value' => 'live', 'label' => __('Live')]
        ];
    }
}
