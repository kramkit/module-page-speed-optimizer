<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public const SECTION = 'kramkit_speed';
    public const ACTIONS = [
        'cms_index_index' => 'home',
        'catalog_category_view' => 'category',
        'catalog_product_view' => 'product',
        'cms_page_view' => 'cms',
        'catalogsearch_result_index' => 'search'
    ];

    private array $preview = [];

    /** Use the chosen profile only while rendering a local CLI snapshot. */
    public function preview(int $storeId, array $settings, callable $render): array
    {
        $previous = $this->preview;
        try {
            $this->preview = [$storeId => $settings];
            return $render();
        } finally {
            $this->preview = $previous;
        }
    }

    public function __construct(private readonly ScopeConfigInterface $scope)
    {
    }

    public function value(string $path, int $storeId): string
    {
        return $this->preview[$storeId][$path] ?? trim((string)$this->scope->getValue(self::SECTION . '/' . $path, ScopeInterface::SCOPE_STORE, $storeId));
    }

    public function flag(string $path, int $storeId): bool
    {
        return $this->value($path, $storeId) === '1';
    }

    public function lines(string $path, int $storeId): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $this->value($path, $storeId))), 'strlen'));
    }

    /** A negative count excludes the action. All unknown actions are protected. */
    public function eager(string $action, int $storeId): int
    {
        if (!isset(self::ACTIONS[$action])) {
            return -1;
        }
        $count = $this->value('pages/' . self::ACTIONS[$action], $storeId);
        return preg_match('/^(?:[0-9]|1[0-9]|20)$/D', $count) ? (int)$count : -1;
    }

    public function eligible(string $action, int $storeId, string $path): bool
    {
        if ($this->eager($action, $storeId) < 0) {
            return false;
        }
        $path = '/' . ltrim(rawurldecode(explode('?', $path, 2)[0]), '/');
        foreach ($this->lines('pages/exclude', $storeId) as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return false;
            }
        }
        return true;
    }
}
