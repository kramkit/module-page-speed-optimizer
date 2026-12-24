<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use KramKit\PageSpeedOptimizer\Model\Config;

class Settings
{
    private const PUBLIC_ROOTS = ['catalog/product', 'catalog/category', 'wysiwyg'];
    private const FORMATS = ['avif', 'webp', 'original'];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array{folders: string[], widths: int[], formats: string[], quality: int, blur?: true, id: string}
     */
    public function forStore(int $storeId): array
    {
        $folders = [];
        foreach ($this->split('media/folders', $storeId) as $folder) {
            if ($this->isPublic($folder)) {
                $folders[] = $folder;
            }
        }
        sort($folders, SORT_STRING);
        $roots = [];
        foreach (array_unique($folders) as $folder) {
            if (!$this->contains($roots, $folder)) {
                $roots[] = $folder;
            }
        }

        $widths = [];
        foreach ($this->split('media/widths', $storeId) as $width) {
            if (ctype_digit($width) && (int) $width >= 64 && (int) $width <= 4096) {
                $widths[] = (int) $width;
            }
        }
        sort($widths, SORT_NUMERIC);
        $settings = [
            'folders' => $roots,
            'widths' => array_slice(array_values(array_unique($widths)), 0, 8),
            'formats' => array_values(array_intersect(self::FORMATS, $this->split('media/formats', $storeId))),
            'quality' => max(50, min(95, (int) ($this->config->value('media/quality', $storeId) ?: '82'))),
        ];
        $settings['id'] = hash('sha256', json_encode([1, $settings], JSON_THROW_ON_ERROR));
        if ($this->config->flag('media/blur', $storeId)) {
            $settings['blur'] = true;
        }
        return $settings;
    }

    public function prefersSmallest(int $storeId): bool
    {
        return $this->config->flag('media/best_format', $storeId);
    }

    public function contains(array $folders, string $path): bool
    {
        foreach ($folders as $folder) {
            if ($path === $folder || str_starts_with($path, $folder . '/')) {
                return true;
            }
        }
        return false;
    }

    private function isPublic(string $folder): bool
    {
        return Paths::validRelative($folder) && $this->contains(self::PUBLIC_ROOTS, $folder);
    }

    private function split(string $path, int $storeId): array
    {
        return array_map('trim', explode(',', $this->config->value($path, $storeId)));
    }
}
