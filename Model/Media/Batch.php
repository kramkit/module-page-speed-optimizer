<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use Psr\Log\LoggerInterface;
use Throwable;

class Batch
{
    private const MAX_LIMIT = 100;
    private const TIME_LIMIT_NS = 15000000000;

    public function __construct(
        private readonly Paths $paths,
        private readonly Settings $settings,
        private readonly Index $index,
        private readonly Processor $processor,
        private readonly Interest $interest,
        private readonly LoggerInterface $logger
    ) {
    }

    public function run(int $storeId, int $limit, bool $dryRun = false): array
    {
        $stats = $this->defaults();
        $stats['dry_run'] = (int) $dryRun;
        if (!$stats['available']) {
            return $stats;
        }

        $settings = $this->settings->forStore($storeId);
        if ($settings['folders'] === [] || $settings['formats'] === []) {
            $stats['complete'] = 1;
            return $stats;
        }
        $state = $this->paths->stateDirectory('', true);
        $lock = $state === null ? false : $this->paths->openWriterLock($state);
        if ($lock === false) {
            $stats['errors'] = 1;
            return $stats;
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                $stats['locked'] = 1;
                return $stats;
            }

            return $this->runLocked(
                $state,
                $storeId,
                $settings,
                max(1, min(self::MAX_LIMIT, $limit)),
                $stats
            );
        } finally {
            fclose($lock);
        }
    }

    public function status(int $storeId): array
    {
        $settings = $this->settings->forStore($storeId);
        $state = $this->paths->readJson($this->paths->stateDirectory(''), $this->stateName($storeId));
        $defaults = $this->defaults();
        if (($state['profile'] ?? '') !== $settings['id'] || !is_array($state['stats'] ?? null)) {
            return $defaults;
        }
        foreach ($defaults as $key => $value) {
            if ($key !== 'available' && is_int($state['stats'][$key] ?? null)) {
                $defaults[$key] = $state['stats'][$key];
            }
        }
        return $defaults;
    }

    private function runLocked(string $state, int $storeId, array $settings, int $limit, array $stats): array
    {
        $deadline = hrtime(true) + self::TIME_LIMIT_NS;
        $stats['finished_at'] = time();
        $encoders = $this->processor->encoders();
        $name = $this->stateName($storeId);
        $checkpoint = $this->paths->readJson($state, $name);
        $savedCursor = $this->restoreCursor($settings, $checkpoint);
        $cursor = new ScanCursor($this->paths, $settings['folders'], $savedCursor['next_root'], $savedCursor['stack']);
        $scanLimit = max(60, $limit * 30);
        $seen = [];
        $priorityLimit = intdiv($limit, 2);
        $priorityDeadline = $deadline - intdiv(self::TIME_LIMIT_NS, 2);
        foreach ($this->interest->sample($storeId, (bool) $stats['dry_run']) as $path) {
            if ($stats['prioritized'] >= $priorityLimit || hrtime(true) >= $priorityDeadline) {
                break;
            }
            if ($this->processPath($path, $settings, $encoders, $stats, $seen)) {
                $stats['prioritized']++;
            }
        }

        while ($stats['processed'] < $limit && $stats['visited'] < $scanLimit && hrtime(true) < $deadline) {
            $path = $cursor->step();
            if ($path === null) {
                $stats['complete'] = 1;
                break;
            }
            $stats['visited']++;
            if ($path !== '') {
                $this->processPath($path, $settings, $encoders, $stats, $seen);
            }
        }

        $stats['finished_at'] = time();
        if (!$stats['dry_run'] && !$this->paths->saveJson($state, $name, [
            'profile' => $settings['id'],
            'cursor' => $stats['complete'] ? [] : $cursor->snapshot(),
            'stats' => $stats,
        ])) {
            $stats['errors']++;
        }

        return $stats;
    }

    private function processPath(string $path, array $settings, string $encoders, array &$stats, array &$seen): bool
    {
        if (isset($seen[$path]) || !$this->settings->contains($settings['folders'], $path)) {
            return false;
        }
        $seen[$path] = true;
        $file = $this->paths->source($path);
        $signature = $file === null ? null : $this->index->signature($file);
        if ($signature === null) {
            $stats['skipped']++;
            return false;
        }
        $entry = $this->index->read($path, $settings['id']);
        if ($this->isCurrent($entry, $signature, $encoders, !empty($settings['blur']))) {
            $stats['unchanged']++;
            return false;
        }

        $stats['processed']++;
        try {
            $result = $this->processor->process($path, $file, $signature, $settings, $encoders, (bool) $stats['dry_run']);
            if ($result['error']) {
                $stats['errors']++;
                return true;
            }
            $entry = $result['entry'];
            if (!$stats['dry_run'] && !$this->index->write($path, $settings['id'], $entry)) {
                $stats['errors']++;
                return true;
            }

            $usable = $entry['sources'] !== [] || isset($entry['fallback']) || isset($entry['placeholder']);
            $stats[$usable ? 'converted' : 'skipped']++;
            $stats['generated'] += $result['generated'];
            $stats['saved_bytes'] += $result['saved_bytes'];
        } catch (Throwable $exception) {
            $stats['errors']++;
            $this->logger->warning('Media optimization could not process an image.', ['exception' => $exception]);
        }
        return true;
    }

    private function isCurrent(array $entry, array $signature, string $encoders, bool $blur): bool
    {
        if (!isset($entry['path']) || ($entry['signature'] ?? null) !== $signature
            || ($entry['encoders'] ?? '') !== $encoders || ($blur && empty($entry['blur']))
        ) {
            return false;
        }
        if (isset($entry['fallback']) && !$this->exists($entry['fallback'])) {
            return false;
        }
        if (isset($entry['placeholder']) && !$this->exists($entry['placeholder'])) {
            return false;
        }
        foreach (($entry['sources'] ?? []) as $candidates) {
            foreach ($candidates as $variant) {
                if (!$this->exists($variant)) {
                    return false;
                }
            }
        }
        return true;
    }

    private function exists(mixed $path): bool
    {
        $file = is_string($path) ? $this->paths->variant($path) : null;
        return $file !== null && @filesize($file) > 0;
    }

    private function restoreCursor(array $settings, array $checkpoint): array
    {
        $empty = ['next_root' => 0, 'stack' => []];
        $cursor = $checkpoint['cursor'] ?? [];
        if (($checkpoint['profile'] ?? '') !== $settings['id'] || !isset($cursor['next_root'], $cursor['stack'])
            || !is_int($cursor['next_root']) || $cursor['next_root'] < 0
            || $cursor['next_root'] > count($settings['folders'])
            || !is_array($cursor['stack']) || !array_is_list($cursor['stack']) || count($cursor['stack']) > 24
        ) {
            return $empty;
        }
        foreach ($cursor['stack'] as $entry) {
            if (!isset($entry['folder'], $entry['offset']) || !is_string($entry['folder'])
                || !Paths::validRelative($entry['folder']) || !$this->settings->contains($settings['folders'], $entry['folder'])
                || !is_int($entry['offset']) || $entry['offset'] < 0
            ) {
                return $empty;
            }
        }
        return $cursor;
    }

    private function stateName(int $storeId): string
    {
        return 'store-' . $storeId . '.json';
    }

    private function defaults(): array
    {
        return [
            'available' => (int) $this->processor->available(),
            'locked' => 0,
            'dry_run' => 0,
            'visited' => 0,
            'processed' => 0,
            'prioritized' => 0,
            'converted' => 0,
            'generated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
            'errors' => 0,
            'saved_bytes' => 0,
            'complete' => 0,
            'finished_at' => 0,
        ];
    }
}
