<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

class Library
{
    private const PAGE_SIZE = 12;
    private const MAX_RECORDS = 192;

    public function __construct(
        private readonly Paths $paths,
        private readonly Index $index,
        private readonly Settings $settings,
        private readonly Variants $variants
    ) {
    }

    /** @return array{rows: array, next: string} */
    public function page(int $storeId, string $cursor = ''): array
    {
        $profile = $this->settings->forStore($storeId);
        $rows = [];
        $next = '';
        $visited = 0;
        foreach ($this->index->walk('index', $cursor, self::MAX_RECORDS) as $record) {
            $visited++;
            $next = $record['cursor'];
            $entry = $record['entry'];
            if (($entry['profile'] ?? '') !== $profile['id'] || !is_string($entry['path'] ?? null)
                || !$this->settings->contains($profile['folders'], $entry['path'])
            ) {
                continue;
            }

            $row = $this->snapshot($entry, $storeId);
            if ($row !== null) {
                $rows[] = $row;
                if (count($rows) === self::PAGE_SIZE) {
                    return ['rows' => $rows, 'next' => $next];
                }
            }
        }

        return ['rows' => $rows, 'next' => $visited === self::MAX_RECORDS ? $next : ''];
    }

    private function snapshot(array $entry, int $storeId): ?array
    {
        $path = $entry['path'];
        $file = $this->paths->source($path);
        $signature = $file === null ? null : $this->index->signature($file);
        $original = $this->variants->publicUrl($path, $storeId);
        if ($signature === null || $signature !== ($entry['signature'] ?? null) || $original === null
            || !is_string($entry['digest'] ?? null)
        ) {
            return null;
        }

        $formats = [];
        $originalBytes = $signature['size'];
        foreach ($this->index->files($entry) as $format => $variant) {
            $optimized = $this->paths->variant($variant);
            $bytes = $optimized === null ? false : @filesize($optimized);
            $url = $this->variants->publicUrl($variant, $storeId);
            if ($bytes > 0 && $bytes < $originalBytes && $url !== null) {
                $formats[$format] = ['url' => $url, 'bytes' => $bytes, 'saved' => $originalBytes - $bytes];
            }
        }
        uasort($formats, static fn (array $a, array $b): int => $a['bytes'] <=> $b['bytes']);

        $duplicates = [];
        foreach ($this->index->duplicates($entry['profile'], $entry['digest']) as $copy) {
            if (!is_string($copy) || $copy === $path) {
                continue;
            }
            $duplicate = $this->index->read($copy, $entry['profile']);
            $copyFile = $this->paths->source($copy);
            if ($copyFile !== null && ($duplicate['digest'] ?? null) === $entry['digest']
                && ($duplicate['signature'] ?? null) === $this->index->signature($copyFile)
            ) {
                $duplicates[] = $copy;
            }
        }
        return [
            'path' => $path,
            'original' => $original,
            'bytes' => $originalBytes,
            'width' => (int) ($entry['width'] ?? 0),
            'height' => (int) ($entry['height'] ?? 0),
            'formats' => $formats,
            'duplicates' => $duplicates,
        ];
    }
}
