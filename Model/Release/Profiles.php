<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Release;

use KramKit\PageSpeedOptimizer\Model\Config\Rules;
use Magento\Framework\Exception\LocalizedException;

class Profiles
{
    /** Profiles never grant permission for tracking, external calls or new background work. */
    public const OPTIONS = [
        'general/compact', 'loading/images', 'loading/priority', 'loading/decode', 'loading/frames',
        'loading/video', 'media/enabled', 'media/dimensions', 'media/best_format', 'assets/print',
        'loading/smart_priority', 'general/adaptive'
    ];

    public const MANAGED = [
        ...self::OPTIONS, 'general/mode', 'assets/defer', 'assets/async', 'assets/footer', 'assets/delay',
        'pages/home', 'pages/category', 'pages/product', 'pages/cms', 'pages/search'
    ];

    public function labels(): array
    {
        return array_combine(self::OPTIONS, [
            __('Compact HTML'), __('Lazy images'), __('First image priority'), __('Async decoding'),
            __('Lazy frames'), __('Video metadata'), __('Prepared pictures'), __('Intrinsic dimensions'),
            __('Smallest format first'), __('Move print CSS'), __('Detect hero image'), __('Adapt to page content')
        ]);
    }

    public function presets(): array
    {
        $safe = array_fill_keys(self::OPTIONS, '0');
        $safe['loading/images'] = $safe['loading/decode'] = $safe['loading/frames'] = '1';
        $balanced = array_replace($safe, [
            'general/compact' => '1', 'loading/priority' => '1', 'loading/smart_priority' => '1',
            'media/enabled' => '1', 'media/dimensions' => '1', 'media/best_format' => '1'
        ]);
        $aggressive = array_replace($balanced, ['loading/video' => '1', 'assets/print' => '1']);
        return [
            'safe' => $safe, 'balanced' => $balanced, 'aggressive' => $aggressive,
            'adaptive' => array_replace($aggressive, ['general/adaptive' => '1'])
        ];
    }

    public function select(string $name, array $custom): array
    {
        if ($name === 'custom') {
            if (array_diff(array_keys($custom), self::OPTIONS) || array_diff(self::OPTIONS, array_keys($custom))) {
                throw new LocalizedException(__('Review all custom profile options before continuing.'));
            }
            return $this->validate($custom);
        }
        return $this->presets()[$name] ?? throw new LocalizedException(__('Choose a valid delivery profile.'));
    }

    public function validate(array $values): array
    {
        foreach ($values as $path => $value) {
            if (!in_array($path, self::MANAGED, true) || !is_string($value) || !Rules::valid($path, $value)) {
                throw new LocalizedException(__('One of the settings is invalid for this operation.'));
            }
        }
        return $values;
    }

    /** Choose a starting point from page evidence. Operators still approve publication. */
    public function recommend(array $routes, array $media, ?array $report): array
    {
        $total = $images = $missing = $lazy = $withoutImages = 0;
        foreach ($routes as $route) {
            $stats = $route['sample']['stats'] ?? [];
            if ($route['eager'] < 0 || !$stats) {
                continue;
            }
            $total++;
            $images += $stats['images'];
            $withoutImages += (int)($stats['images'] === 0);
            $lazy += $stats['lazy'];
            $missing += $stats['missing_size'] ?? 0;
        }
        $tips = [];
        if (!$total) {
            $tips[] = __('Start in Preview. Open an uncached home page, category and product to collect samples.');
        }
        if ($missing) {
            $tips[] = __('%1 sampled images lack both dimensions. Prepare their sources and reserve space in the theme.', $missing);
        }
        if ($images && !$media['finished_at']) {
            $tips[] = __('The samples include %1 images. Test a media batch before enabling responsive pictures.', $images);
        }
        if ($lazy) {
            $tips[] = __('Review the %1 lazy hints in these samples. Keep every visible hero and gallery cover eager.', $lazy);
        }
        if (!$report) {
            $tips[] = __('Import a Lighthouse baseline for the same device and page you plan to retest.');
        }
        $unstable = $report && $report['metrics']['cls'] > $report['budgets']['cls'];
        if ($unstable) {
            $tips[] = __('Layout shift exceeds the budget. Start with a conservative profile and check image dimensions.');
        }
        $preset = 'safe';
        if ($total >= 2 && !$unstable && !$media['errors']) {
            $preset = $withoutImages ? 'adaptive' : 'balanced';
            if ($withoutImages) {
                $tips[] = __('%1 page types have no eligible images. Adaptive can skip their HTML rewrite while keeping explicit delivery rules.', $withoutImages);
            }
        }
        return [
            'preset' => $preset,
            'tips' => $tips, 'samples' => $total, 'images' => $images, 'lazy' => $lazy, 'missing' => $missing
        ];
    }
}
