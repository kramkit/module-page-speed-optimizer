<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Block\Adminhtml;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Vitals\Metrics;
use KramKit\PageSpeedOptimizer\Model\Vitals\Report;
use Magento\Backend\Block\Template;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;

class Vitals extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Config $config,
        private readonly Report $report,
        private readonly AuthorizationInterface $access,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function status(int $storeId): Phrase
    {
        if (!$this->config->flag('vitals/enabled', $storeId)) {
            return __('Collection off');
        }
        return $this->config->value('general/mode', $storeId) === 'live'
            ? __('Collection enabled')
            : __('Paused outside Live mode');
    }

    public function snapshot(int $storeId): ?array
    {
        try {
            return $this->report->build($storeId, [
                'days' => (int)$this->getRequest()->getParam('vitals_days'),
                'page' => $this->getRequest()->getParam('vitals_page'),
                'device' => $this->getRequest()->getParam('vitals_device'),
                'browser' => $this->getRequest()->getParam('vitals_browser')
            ]);
        } catch (\Throwable $error) {
            $this->_logger->warning('Storefront vital aggregates are unavailable.', ['exception' => $error]);
            return null;
        }
    }

    public function settingsUrl(int $storeId): string
    {
        return $this->access->isAllowed('KramKit_PageSpeedOptimizer::config')
            ? $this->getUrl('adminhtml/system_config/edit', ['section' => Config::SECTION, 'store' => $storeId])
            : '';
    }

    public function labels(): array
    {
        return [
            'page' => ['home' => __('Home'), 'category' => __('Category'), 'product' => __('Product'),
                'cms' => __('CMS'), 'search' => __('Search')],
            'device' => ['mobile' => __('Mobile'), 'tablet' => __('Tablet'), 'desktop' => __('Desktop')],
            'browser' => ['chrome' => __('Chrome'), 'edge' => __('Edge'), 'firefox' => __('Firefox'),
                'safari' => __('Safari'), 'other' => __('Other')],
            'element' => ['image' => __('Image'), 'text' => __('Text'), 'other' => __('Other')],
            'metric' => ['lcp' => __('Largest Contentful Paint'), 'inp' => __('Interaction to Next Paint'),
                'cls' => __('Cumulative Layout Shift'), 'fcp' => __('First Contentful Paint'),
                'ttfb' => __('Time to First Byte')]
        ];
    }

    public function value(string $metric, ?int $value): Phrase
    {
        if ($value === null) {
            return __('—');
        }
        return $metric === 'cls' ? __('%1', number_format($value / 1000, 3)) : __('%1 ms', number_format($value));
    }

    public function advice(string $metric): Phrase
    {
        return match ($metric) {
            'lcp' => __('Inspect the largest above-the-fold image and its priority in the affected page type.'),
            'inp' => __('Record a slow interaction in browser developer tools and inspect long main-thread tasks.'),
            'cls' => __('Reserve space for images, banners, and content inserted after load.'),
            'fcp' => __('Inspect render-blocking CSS and JavaScript for the affected page type.'),
            default => __('Check storefront page-cache hits and compare origin response times.')
        };
    }

    /** Normalize daily values onto the same vertical scale as the metric target. */
    public function chart(array $trends, string $metric): array
    {
        $scale = Metrics::THRESHOLDS[$metric];
        foreach ($trends as $stats) {
            $scale = max($scale, $stats[$metric]['p75'] ?? 0);
        }
        $dots = [];
        $segments = [];
        $step = 288 / max(1, count($trends) - 1);
        $index = 0;
        $previous = null;
        foreach ($trends as $date => $stats) {
            $p75 = $stats[$metric]['p75'];
            if ($p75 !== null) {
                $x = (int)round(6 + $step * $index);
                $y = (int)round(54 - 48 * $p75 / $scale);
                $dots[] = [$x, $y, $date, $p75];
                if ($previous !== null) {
                    $segments[] = [$previous[0], $previous[1], $x, $y];
                }
                $previous = [$x, $y];
            } else {
                $previous = null;
            }
            ++$index;
        }
        $target = (int)round(54 - 48 * Metrics::THRESHOLDS[$metric] / $scale);
        return compact('dots', 'segments', 'target');
    }
}
