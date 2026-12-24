<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use Magento\Store\Model\StoreManagerInterface;

class Cleanup
{
    private const GRACE = 7 * 86400;

    public function __construct(
        private readonly Paths $paths,
        private readonly Index $index,
        private readonly Settings $settings,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function run(int $limit, bool $dryRun): array
    {
        $stats = [
            'dry_run' => (int) $dryRun,
            'visited' => 0,
            'stale' => 0,
            'eligible' => 0,
            'deleted' => 0,
            'eligible_bytes' => 0,
            'retained' => 0,
            'locked' => 0,
            'errors' => 0,
        ];
        $state = $this->paths->stateDirectory('', true);
        $lock = $state !== null && $this->paths->mediaAvailable() ? $this->paths->openWriterLock($state) : false;
        if ($lock === false) {
            $stats['errors']++;
            return $stats;
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                $stats['locked'] = 1;
                return $stats;
            }

            $profiles = [];
            foreach ($this->stores->getStores() as $store) {
                $profiles[$this->settings->forStore((int) $store->getId())['id']] = true;
            }
            if ($profiles === []) {
                $stats['errors']++;
                return $stats;
            }

            return $this->sweep($state, $profiles, max(1, min(100, $limit)), $stats, $dryRun);
        } finally {
            fclose($lock);
        }
    }

    private function sweep(string $state, array $profiles, int $limit, array $stats, bool $dryRun): array
    {
        $previous = $this->paths->readJson($state, 'cleanup.json');
        $cursor = is_string($previous['cursor'] ?? null) ? $previous['cursor'] : '';
        $next = '';
        $now = time();
        foreach ($this->index->walk('assets', $cursor, $limit) as $record) {
            $stats['visited']++;
            $next = $record['cursor'];
            $key = $record['key'];
            $asset = $record['entry'];
            if (!$this->valid($key, $asset)) {
                continue;
            }

            $manifest = $this->index->read($asset['path'], $asset['profile']);
            $source = $this->paths->source($asset['path']);
            $current = isset($profiles[$asset['profile']]) && ($manifest['asset'] ?? null) === $key
                && $source !== null && ($manifest['signature'] ?? null) === $this->index->signature($source);
            $staleAt = is_int($asset['stale_at'] ?? null) ? $asset['stale_at'] : 0;
            if ($current) {
                $stats['retained']++;
                if ($staleAt > 0) {
                    $this->mark($asset, $key, 0, $dryRun, $stats);
                }
                continue;
            }

            $stats['stale']++;
            if ($staleAt < 1 || $staleAt > $now) {
                $this->mark($asset, $key, $now, $dryRun, $stats);
                continue;
            }
            if ($staleAt > $now - self::GRACE) {
                continue;
            }

            $this->removeFiles($key, $asset, $stats, $dryRun);
        }

        if (!$dryRun && !$this->paths->saveJson($state, 'cleanup.json', [
            'cursor' => $stats['visited'] < $limit ? '' : $next,
        ])) {
            $stats['errors']++;
        }
        return $stats;
    }

    private function valid(string $key, array $asset): bool
    {
        if (!is_string($asset['path'] ?? null) || !Paths::validRelative($asset['path'])
            || !is_array($asset['files'] ?? null)
        ) {
            return false;
        }
        foreach (['profile', 'encoders', 'digest'] as $field) {
            if (!is_string($asset[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $asset[$field])) {
                return false;
            }
        }
        return Index::assetKey($asset['path'], $asset['profile'], $asset['encoders'], $asset['digest']) === $key;
    }

    private function mark(array $asset, string $key, int $time, bool $dryRun, array &$stats): void
    {
        $asset['stale_at'] = $time;
        if (!$dryRun && !$this->index->assetRecord($key, $asset)) {
            $stats['errors']++;
        }
    }

    private function removeFiles(string $key, array $asset, array &$stats, bool $dryRun): void
    {
        $remaining = [];
        foreach ($asset['files'] as $path) {
            if (!is_string($path) || !str_starts_with(basename($path), $key . '-')) {
                continue;
            }
            $file = $this->paths->variant($path);
            if ($file === null) {
                continue;
            }
            $stats['eligible']++;
            $stats['eligible_bytes'] += (int) @filesize($file);
            if (!$dryRun) {
                if (@unlink($file)) {
                    $stats['deleted']++;
                } else {
                    $stats['errors']++;
                    $remaining[] = $path;
                }
            }
        }

        if (!$dryRun) {
            if ($remaining === []) {
                $parent = $this->paths->stateDirectory('assets/' . substr($key, 0, 2));
                $record = $this->paths->regularFile($parent, $key . '.json');
                if ($record !== null && !@unlink($record)) {
                    $stats['errors']++;
                }
            } else {
                $asset['files'] = $remaining;
                if (!$this->index->assetRecord($key, $asset)) {
                    $stats['errors']++;
                }
            }
        }
    }
}
