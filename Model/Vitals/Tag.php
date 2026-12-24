<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Vitals;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;

final class Tag
{
    public function __construct(
        private readonly Config $config,
        private readonly Repository $assets,
        private readonly UrlInterface $urls,
        private readonly Http $request,
        private readonly Escaper $escaper
    ) {
    }

    public function render(int $storeId, string $action): string
    {
        if (!$this->config->flag('vitals/enabled', $storeId) || !isset(Config::ACTIONS[$action])) {
            return '';
        }
        $asset = $this->assets->getUrl('KramKit_PageSpeedOptimizer::js/vitals.js');
        $endpoint = $this->urls->getUrl('kkspeed_vitals/beacon/index', [
            '_scope' => $storeId,
            '_secure' => $this->request->isSecure(),
            '_nosid' => true
        ]);
        return '<script defer src="' . $this->escaper->escapeUrl($asset)
            . '" data-endpoint="' . $this->escaper->escapeHtmlAttr($endpoint)
            . '" data-page="' . $this->escaper->escapeHtmlAttr(Config::ACTIONS[$action])
            . '" referrerpolicy="no-referrer"></script>';
    }
}
