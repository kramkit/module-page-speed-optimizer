<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class Variants
{
    public function __construct(
        private readonly Paths $paths,
        private readonly Settings $settings,
        private readonly Index $index,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * @return array{width: int, height: int, sources: array<string, string>, fallback?: string, preferred?: string, placeholder?: string}|array{}
     */
    public function lookup(string $url, int $storeId): array
    {
        $media = $this->matchMediaUrl($url, $storeId);
        if ($media === null) {
            return [];
        }
        [$relative, $base] = $media;
        $settings = $this->settings->forStore($storeId);
        if (!$this->settings->contains($settings['folders'], $relative)) {
            return [];
        }

        $file = $this->paths->source($relative);
        $signature = $file === null ? null : $this->index->signature($file);
        if ($signature === null) {
            return [];
        }
        $entry = $this->index->read($relative, $settings['id']);
        $width = $entry['width'] ?? 0;
        $height = $entry['height'] ?? 0;
        if (($entry['signature'] ?? null) !== $signature || !is_int($width) || $width < 1
            || !is_int($height) || $height < 1
        ) {
            return [];
        }

        $sources = [];
        $sizes = [];
        $rank = $this->settings->prefersSmallest($storeId);
        foreach (['image/avif' => '.avif', 'image/webp' => '.webp'] as $mime => $extension) {
            $paths = $entry['sources'][$mime] ?? [];
            if (!is_array($paths) || !$this->existing($paths[$width] ?? null, $extension)) {
                continue;
            }
            if ($rank) {
                $candidateFile = $this->paths->variant($paths[$width]);
                if ($candidateFile !== null) {
                    $sizes[$mime] = (int) @filesize($candidateFile);
                }
            }
            $candidates = [];
            foreach ($paths as $candidateWidth => $path) {
                if (is_int($candidateWidth) && $candidateWidth >= 1 && $candidateWidth <= $width
                    && $this->existing($path, $extension)
                ) {
                    $candidates[] = $base . $path . ' ' . $candidateWidth . 'w';
                }
            }
            $sources[$mime] = implode(', ', $candidates);
        }

        $fallback = $entry['fallback'] ?? null;
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        $variants = ['width' => $width, 'height' => $height, 'sources' => $sources];
        if ($this->existing($fallback, '.' . $extension)) {
            $variants['fallback'] = $base . $fallback;
        }
        if ($sizes !== []) {
            asort($sizes, SORT_NUMERIC);
            $variants['preferred'] = array_key_first($sizes);
        }
        if (!empty($settings['blur']) && $this->existing($entry['placeholder'] ?? null, '.png')) {
            $variants['placeholder'] = $base . $entry['placeholder'];
        }
        return $sources !== [] || isset($variants['fallback']) || isset($variants['placeholder']) ? $variants : [];
    }

    public function publicUrl(string $relative, int $storeId): ?string
    {
        if (!Paths::validRelative($relative)) {
            return null;
        }
        try {
            $url = $this->stores->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
        } catch (NoSuchEntityException) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []
        ) {
            return null;
        }
        return rtrim($url, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
    }

    /** @return string[] */
    public function publicSourcePaths(array $urls, int $storeId): array
    {
        $settings = $this->settings->forStore($storeId);
        $paths = [];
        foreach ($urls as $url) {
            $media = is_string($url) ? $this->matchMediaUrl($url, $storeId) : null;
            if ($media === null) {
                continue;
            }
            $relative = $media[0];
            if (!isset($paths[$relative]) && $this->settings->contains($settings['folders'], $relative)
                && strpbrk($relative, '?#') === false && $this->paths->source($relative) !== null
            ) {
                $paths[$relative] = true;
            }
        }
        return array_keys($paths);
    }

    private function existing(mixed $path, string $extension): bool
    {
        if (!is_string($path) || !str_ends_with($path, $extension)) {
            return false;
        }
        $file = $this->paths->variant($path);
        return $file !== null && @filesize($file) > 0;
    }

    private function matchMediaUrl(string $url, int $storeId): ?array
    {
        if ($url === '' || strlen($url) > 4096 || preg_match('~[\x00-\x20\x7f\\\\]~', $url)) {
            return null;
        }
        $requested = parse_url($url);
        if ($requested === false || !isset($requested['path']) || !str_starts_with($requested['path'], '/')
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($requested)) !== []
            || (isset($requested['scheme']) && !isset($requested['host']))
        ) {
            return null;
        }

        try {
            $store = $this->stores->getStore($storeId);
            $mediaUrl = $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA);
            $base = parse_url($mediaUrl);
            if ($base === false || !$this->sameHost($requested, $base)) {
                $base = null;
                if (isset($requested['host'], $requested['scheme'])
                    && in_array(strtolower($requested['scheme']), ['http', 'https'], true)
                ) {
                    $mediaUrl = $store->getBaseUrl(
                        UrlInterface::URL_TYPE_MEDIA,
                        strtolower($requested['scheme']) === 'https'
                    );
                    $base = parse_url($mediaUrl);
                }
            }
        } catch (NoSuchEntityException) {
            return null;
        }
        if (!is_array($base) || !isset($base['scheme'], $base['host']) || !$this->sameHost($requested, $base)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($base)) !== []
            || !in_array(strtolower($base['scheme']), ['http', 'https'], true)
        ) {
            return null;
        }

        $prefix = rtrim($base['path'] ?? '', '/') . '/';
        if (!str_starts_with($requested['path'], $prefix)) {
            return null;
        }
        $encoded = substr($requested['path'], strlen($prefix));
        if (preg_match('~%(?:2f|5c)|%(?![0-9a-f]{2})~i', $encoded)) {
            return null;
        }
        $relative = rawurldecode($encoded);
        if (!Paths::validRelative($relative) || !preg_match('~\.(jpe?g|png|gif)$~iD', $relative)) {
            return null;
        }

        return [$relative, isset($requested['host']) ? rtrim($mediaUrl, '/') . '/' : $prefix];
    }

    private function sameHost(array $requested, array $base): bool
    {
        if (!isset($requested['host'])) {
            return true;
        }
        if (!isset($base['host'], $base['scheme']) || strcasecmp($requested['host'], $base['host']) !== 0) {
            return false;
        }
        $scheme = strtolower($base['scheme']);
        if (isset($requested['scheme']) && strcasecmp($requested['scheme'], $scheme) !== 0) {
            return false;
        }
        $defaultPort = $scheme === 'https' ? 443 : 80;
        return ($requested['port'] ?? $defaultPort) === ($base['port'] ?? $defaultPort);
    }
}
