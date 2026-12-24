<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use KramKit\PageSpeedOptimizer\Model\Config;

class Interest
{
    private const PER_RESPONSE = 12;
    private const PER_ACTION = 18;
    private const PER_BATCH = 48;
    private const LIFETIME = 86400;
    private const REFRESH_INTERVAL = 300;

    public function __construct(
        private readonly Config $config,
        private readonly Variants $variants,
        private readonly Paths $paths
    ) {
    }

    /** @param string[] $urls */
    public function record(int $storeId, string $action, array $urls): void
    {
        $scope = Config::ACTIONS[$action] ?? null;
        if ($scope === null || !$this->enabled($storeId) || $urls === []) {
            return;
        }

        $paths = $this->variants->publicSourcePaths(array_slice($urls, 0, self::PER_RESPONSE), $storeId);
        if ($paths === []) {
            return;
        }

        $parent = $this->paths->stateDirectory('viewed/store-' . $storeId, true);
        if ($parent !== null) {
            $this->update($parent, $scope, $paths);
        }
    }

    /** @return string[] */
    public function sample(int $storeId, bool $dryRun): array
    {
        $scopes = $this->enabled($storeId) ? array_values(Config::ACTIONS) : [];
        if ($storeId > 0 && $this->config->flag('media/optimize_uploads', $storeId)) {
            $scopes[] = 'uploads';
        }
        if ($scopes === []) {
            return [];
        }
        $parent = $this->paths->stateDirectory('viewed/store-' . $storeId);
        if ($parent === null) {
            return [];
        }

        $now = time();
        $observed = $uploads = [];
        foreach ($scopes as $scope) {
            $stored = $this->paths->readJson($parent, $scope . '.json');
            $active = $this->active($stored, $now);
            if (!$dryRun && $active !== $stored) {
                $this->update($parent, $scope, []);
            }
            if ($scope === 'uploads') {
                $uploads = $active;
            } else {
                foreach ($active as $path => $observedAt) {
                    $observed[$path] = max($observed[$path] ?? 0, $observedAt);
                }
            }
        }

        arsort($uploads, SORT_NUMERIC);
        arsort($observed, SORT_NUMERIC);
        return array_slice(array_keys($uploads + $observed), 0, self::PER_BATCH);
    }

    /** @param string[] $paths */
    public function recordUpload(int $storeId, array $paths): void
    {
        if ($storeId < 1 || !$this->config->flag('media/optimize_uploads', $storeId)) {
            return;
        }
        $urls = [];
        foreach (array_slice($paths, 0, self::PER_RESPONSE) as $path) {
            if (is_string($path) && str_starts_with($path, 'catalog/product/')) {
                $urls[] = $this->variants->publicUrl($path, $storeId);
            }
        }
        $valid = $this->variants->publicSourcePaths($urls, $storeId);
        $parent = $valid === [] ? null : $this->paths->stateDirectory('viewed/store-' . $storeId, true);
        if ($parent !== null) {
            $this->update($parent, 'uploads', $valid);
        }
    }

    private function enabled(int $storeId): bool
    {
        return $storeId > 0 && $this->config->flag('media/viewed', $storeId);
    }

    private function active(array $stored, int $now): array
    {
        $active = [];
        foreach ($stored as $path => $observedAt) {
            if (is_string($path) && Paths::validRelative($path) && strpbrk($path, '?#') === false
                && is_int($observedAt) && $observedAt > $now - self::LIFETIME && $observedAt <= $now
            ) {
                $active[$path] = $observedAt;
            }
        }
        return $active;
    }

    private function update(string $parent, string $scope, array $paths): void
    {
        $lockPath = $parent . '/' . $scope . '.lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
            return;
        }
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }

            $file = $scope . '.json';
            $now = time();
            $stored = $this->paths->readJson($parent, $file);
            $active = $this->active($stored, $now);
            $updates = [];
            foreach ($paths as $path) {
                if (($active[$path] ?? 0) <= $now - self::REFRESH_INTERVAL) {
                    $updates[$path] = $now;
                }
            }
            if ($updates === [] && $active === $stored) {
                return;
            }
            $merged = $updates + $active;
            arsort($merged, SORT_NUMERIC);
            $this->paths->saveJson($parent, $file, array_slice($merged, 0, self::PER_ACTION, true));
        } finally {
            fclose($lock);
        }
    }
}
