<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

use KramKit\PageSpeedOptimizer\Model\Media\Variants;

class Images
{
    public function __construct(private readonly Variants $variants)
    {
    }

    public function render(
        array $token,
        int $store,
        int $eager,
        bool $inPicture,
        array $flags,
        array &$stats
    ): string {
        $raw = $token['raw'];
        $a = $token['attrs'];
        $stats['images']++;
        if (!isset($a['width']) && !isset($a['height'])) {
            $stats['missing_size']++;
        }
        $hero = $flags['smart_priority'] ? $flags['hero'] === $token['start'] : $stats['images'] === 1;
        $hero = $hero && $flags['priority'] && $eager > 0;
        $loading = strtolower($a['loading'] ?? '');
        $late = !$hero && $stats['images'] > $eager && $loading !== 'eager'
            && strtolower($a['fetchpriority'] ?? '') !== 'high';
        $add = [];
        if ($flags['images'] && $late && !isset($a['loading'])) {
            $add['loading'] = 'lazy';
            $stats['lazy']++;
        }
        if ($hero
            && $loading !== 'lazy' && !isset($a['fetchpriority'])) {
            $add['fetchpriority'] = 'high';
            $stats['priority']++;
        }
        if ($flags['decode'] && $late && !isset($a['decoding'])) {
            $add['decoding'] = 'async';
            $stats['decoding']++;
        }
        $sources = '';
        if ($flags['enabled'] && !$inPicture && !isset($a['srcset']) && $stats['images'] <= 150) {
            $variant = $this->variants->lookup($a['src'], $store);
            if ($variant && $flags['dimensions'] && !isset($a['width']) && !isset($a['height'])) {
                $add += ['width' => $variant['width'], 'height' => $variant['height']];
                $stats['dimensions']++;
            }
            if (!empty($variant['fallback']) && $token['srcSpan']) {
                [$offset, $length] = $token['srcSpan'];
                $raw = substr_replace($raw, ' src="' . Markup::escape($variant['fallback']) . '"', $offset, $length);
                $stats['fallbacks']++;
            }
            if ($flags['blur'] && $late && !empty($variant['placeholder'])) {
                $add['data-kk-preview'] = $variant['placeholder'];
            }
            $order = ($variant['preferred'] ?? '') === 'image/webp' ? ['image/webp', 'image/avif'] : ['image/avif', 'image/webp'];
            foreach ($order as $type) {
                $srcset = $variant['sources'][$type] ?? '';
                if ($srcset !== '') {
                    $attrs = ['type' => $type, 'srcset' => $srcset];
                    if (isset($a['sizes'])) {
                        $attrs['sizes'] = $a['sizes'];
                    }
                    $sources .= Markup::add('<source>', 'source', $attrs);
                }
            }
        }
        $raw = Markup::add($raw, 'img', $add);
        if ($sources !== '') {
            $stats['pictures']++;
            return '<picture>' . $sources . $raw . '</picture>';
        }
        return $raw;
    }
}
