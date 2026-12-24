<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Vitals;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Filesystem\DirectoryList;

/** Keeps daily histogram shards and an anonymous per-store admission counter. */
final class Storage
{
    public const RETENTION_DAYS = 90;
    public const SECONDS_PER_DAY = 86400;
    private const PER_MINUTE = 240;
    private const MAX_BYTES = 65536;

    public function __construct(private readonly DirectoryList $paths)
    {
    }

    public function record(int $storeId, array $beacon, ?int $now = null): bool
    {
        $now ??= time();
        $directory = $this->storeDirectory($storeId, true);
        $lock = $this->lock($directory);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $minute = intdiv($now, 60);
            $limit = $directory . '/rate.json';
            $rate = $this->read($limit);
            $count = ($rate['minute'] ?? null) === $minute ? (int)($rate['count'] ?? 0) : 0;
            if ($count >= self::PER_MINUTE) {
                return false;
            }
            if (intdiv((int)($rate['minute'] ?? 0), 1440) !== intdiv($minute, 1440)) {
                $this->pruneStore($directory, $now);
            }
            $this->write($limit, ['minute' => $minute, 'count' => $count + 1]);

            $file = $directory . '/' . gmdate('Y-m-d', $now) . '-' . $beacon['page'] . '.json';
            $rows = $this->read($file);
            $device = $beacon['device'];
            $browser = $beacon['browser'];
            foreach ($beacon['buckets'] as $metric => $bucket) {
                $rows[$device][$browser][$metric][$bucket] = ($rows[$device][$browser][$metric][$bucket] ?? 0) + 1;
            }
            if ($beacon['element'] !== null) {
                $kind = $beacon['element'];
                $rows[$device][$browser]['lcp_element'][$kind] = ($rows[$device][$browser]['lcp_element'][$kind] ?? 0) + 1;
            }
            $this->write($file, $rows);
            return true;
        } finally {
            fclose($lock);
        }
    }

    public function day(int $storeId, int $timestamp, string $page): array
    {
        $directory = $this->storeDirectory($storeId);
        if (!in_array($page, Config::ACTIONS, true)) {
            return [];
        }
        return $this->read($directory . '/' . gmdate('Y-m-d', $timestamp) . '-' . $page . '.json');
    }

    public function prune(?int $now = null): void
    {
        $now ??= time();
        foreach (new \FilesystemIterator($this->directory(), \FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isLink() || !$entry->isDir() || !preg_match('/^store-[1-9][0-9]*$/D', $entry->getFilename())) {
                continue;
            }
            $directory = $entry->getPathname();
            $lock = $this->lock($directory);
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    continue;
                }
                $this->pruneStore($directory, $now);
            } finally {
                fclose($lock);
            }
        }
    }

    public function exists(): bool
    {
        return is_dir($this->directory());
    }

    private function pruneStore(string $directory, int $now): void
    {
        $oldest = gmdate('Y-m-d', $now - (self::RETENTION_DAYS - 1) * self::SECONDS_PER_DAY);
        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
            $name = $file->getFilename();
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $expired = preg_match('/^(\d{4}-\d{2}-\d{2})-([a-z]+)\.json$/D', $name, $match)
                && strcmp($match[1], $oldest) < 0;
            $interrupted = preg_match('/^\.write-[a-zA-Z0-9]+$/D', $name) && $file->getMTime() < $now - 3600;
            $oldRate = $name === 'rate.json' && $file->getMTime() < $now - self::SECONDS_PER_DAY;
            if (($expired || $interrupted || $oldRate) && !@unlink($file->getPathname())) {
                throw new \RuntimeException('Unable to prune vital aggregates.');
            }
        }
    }

    private function storeDirectory(int $storeId, bool $create = false): string
    {
        if ($storeId <= 0) {
            throw new \InvalidArgumentException('Invalid store view for vital aggregates.');
        }
        $root = $this->directory($create);
        $path = $root . '/store-' . $storeId;
        $this->checkDirectory($path, $create);
        return $path;
    }

    private function directory(bool $create = false): string
    {
        $parent = $this->paths->getPath(DirectoryList::VAR_DIR) . '/kramkit-pagespeed';
        $this->checkDirectory($parent, $create);
        $path = $parent . '/vitals';
        $this->checkDirectory($path, $create);
        return $path;
    }

    private function checkDirectory(string $path, bool $create): void
    {
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new \RuntimeException('Vital aggregates require a private directory.');
        }
        if ($create && !is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new \RuntimeException('Unable to create the vital aggregate directory.');
        }
    }

    /** @return resource */
    private function lock(string $directory)
    {
        $path = $directory . '/write.lock';
        $this->checkFile($path);
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to access the vital aggregate lock.');
        }
        return $lock;
    }

    private function checkFile(string $path): void
    {
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Vital aggregates require regular files.');
        }
    }

    private function read(string $path): array
    {
        $this->checkFile($path);
        if (!is_file($path)) {
            return [];
        }
        $payload = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        // Cleanup may unlink an old file between the existence check and read.
        if ($payload === false) {
            clearstatcache(true, $path);
        }
        if ($payload === false && !file_exists($path)) {
            return [];
        }
        if ($payload === false || strlen($payload) > self::MAX_BYTES) {
            throw new \RuntimeException('Unable to read vital aggregates.');
        }
        $data = json_decode($payload, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid vital aggregates.');
        }
        return $data;
    }

    private function write(string $path, array $data): void
    {
        $this->checkFile($path);
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        if (strlen($payload) > self::MAX_BYTES) {
            throw new \RuntimeException('Vital aggregate capacity exceeded.');
        }
        $directory = realpath(dirname($path));
        if ($directory === false) {
            throw new \RuntimeException('Unable to locate the vital aggregate directory.');
        }
        $temporary = @tempnam($directory, '.write-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to create a vital aggregate file.');
        }
        try {
            if (dirname($temporary) !== $directory || !chmod($temporary, 0600)
                || file_put_contents($temporary, $payload) !== strlen($payload) || !rename($temporary, $path)) {
                throw new \RuntimeException('Unable to replace a vital aggregate file.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
