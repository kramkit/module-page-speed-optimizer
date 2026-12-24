<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Block\Adminhtml;

use KramKit\PageSpeedOptimizer\Model\Audit\History;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Media\Batch;
use KramKit\PageSpeedOptimizer\Model\Samples;
use KramKit\PageSpeedOptimizer\Model\Release\Profiles;
use KramKit\PageSpeedOptimizer\Model\Release\Revisions;
use Magento\Backend\Block\Template;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\AuthorizationInterface;
use Magento\Store\Model\StoreManagerInterface;

class Desk extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly AuthorizationInterface $access,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Samples $samples,
        private readonly Batch $batch,
        private readonly History $history,
        private readonly Profiles $profiles,
        private readonly Revisions $revisions,
        private readonly SettingChecker $checker,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function can(string $permission): bool
    {
        return $this->access->isAllowed('KramKit_PageSpeedOptimizer::' . $permission);
    }

    public function snapshot(): array
    {
        $options = $this->stores->getStores();
        $id = (int)$this->getRequest()->getParam('store');
        $current = $options[$id] ?? $this->stores->getDefaultStoreView() ?: reset($options);
        $id = (int)$current->getId();
        $values = [];
        foreach ([
            'general/mode', 'media/enabled', 'media/schedule', 'media/limit', 'media/quality', 'media/widths',
            'media/formats', 'assets/bundles', 'budget/remote', 'budget/lcp', 'budget/cls', 'budget/tbt', 'budget/score', 'budget/regression'
        ] as $key) {
            $values[$key] = $this->config->value($key, $id);
        }
        $labels = [
            'cms_index_index' => __('Home'), 'catalog_category_view' => __('Category'),
            'catalog_product_view' => __('Product'), 'cms_page_view' => __('CMS'), 'catalogsearch_result_index' => __('Search')
        ];
        $samples = $this->samples->recent($id);
        $routes = [];
        foreach ($labels as $action => $label) {
            $routes[] = ['label' => $label, 'eager' => $this->config->eager($action, $id), 'sample' => $samples[$action] ?? []];
        }
        try {
            $runs = array_slice($this->history->recent($id), 0, 20);
        } catch (\Throwable $error) {
            $this->_logger->warning('Page speed history is unavailable.', ['exception' => $error]);
            $runs = null;
        }
        $locked = $this->checker->isReadOnly(Config::SECTION . '/general/mode', 'stores', $current->getCode());
        $media = $this->batch->status($id);
        $navigation = [
            'overview' => __('Overview'), 'optimization' => __('Optimization'), 'lab' => __('Speed Lab'),
            'media' => __('Media Library'), 'scripts' => __('Script Manager'), 'cache' => __('Cache Center'),
            'vitals' => __('Real User Experience'), 'advice' => __('Recommendations'), 'history' => __('History & Rollback')
        ];
        foreach (['cache' => 'cache', 'vitals' => 'vitals', 'scripts' => 'config', 'history' => 'config'] as $tab => $acl) {
            if (!$this->can($acl)) {
                unset($navigation[$tab]);
            }
        }
        $panel = (string)$this->getRequest()->getParam('panel');
        $panel = isset($navigation[$panel]) ? $panel : 'overview';
        $policy = $this->can('config') ? $this->revisions->state($id) : ['token' => '', 'values' => []];
        $changes = $this->can('config') ? $this->revisions->recent($id, $panel === 'history' ? 50 : 1) : [];
        $unchanged = $changes && $this->revisions->matchesRevision($changes[0]['fingerprint'], $policy);
        $suggestion = $this->profiles->recommend($routes, $media, $runs[0] ?? null);
        $presets = $this->profiles->presets();
        $labels = $this->profiles->labels();
        return compact('options', 'current', 'id', 'values', 'routes', 'media', 'runs', 'locked',
            'navigation', 'panel', 'changes', 'unchanged', 'policy', 'suggestion', 'presets', 'labels');
    }

    public function child(string $alias, int $store): string
    {
        $child = $this->getChildBlock($alias);
        if (!$child) {
            return '';
        }
        $child->setData('store_id', $store);
        return $this->getChildHtml($alias, false);
    }

    /** Highlight one practical next step for each failed metric. */
    public function advice(array $report): array
    {
        $items = [];
        foreach ($report['metrics'] as $name => $value) {
            $threshold = $report['budgets'][$name];
            $regressed = ($report['regressions'][$name] ?? 0) > ($report['regression_limit'] ?? 10);
            if (!$regressed && ($name === 'score' ? $value >= $threshold : $value <= $threshold)) {
                continue;
            }
            $items[] = match ($name) {
                'lcp_ms' => __('Check the largest visible image. Keep it eager, exclude icons from the priority count and preload only the correct viewport variant.'),
                'cls' => __('Reserve space for banners, images and embeds. Inspect missing dimensions and check whether a font swap moves the layout.'),
                'tbt_ms' => __('Inspect long JavaScript tasks. Defer one independent script, then retest product options and the mini cart.'),
                default => __('Compare the same page and device with the previous build. Review the Lighthouse opportunities before changing more settings.')
            };
        }
        return $items;
    }

    public function bytes(int $bytes): string
    {
        return $bytes < 1024 ? $bytes . ' B' : number_format($bytes / 1024, 1) . ' KiB';
    }
}
