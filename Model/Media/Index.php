<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use FilesystemIterator;
use RuntimeException;

class Index
{
    public function __construct(private readonly Paths $paths)
    {
    }

    public function read(string $path, string $profile): array
    {
        $key = $this->key($path, $profile);
        return $this->paths->readJson($this->paths->stateDirectory('index/' . substr($key, 0, 2)), $key . '.json');
    }

    public function write(string $path, string $profile, array $entry): bool
    {
        $key = $this->key($path, $profile);
        $parent = $this->paths->stateDirectory('index/' . substr($key, 0, 2), true);
        $entry['path'] = $path;
        $entry['profile'] = $profile;
        if ($parent === null || !$this->writeOwnership($entry)) {
            return false;
        }

        return $this->writeDuplicate($entry) && $this->paths->saveJson($parent, $key . '.json', $entry);
    }

    public static function assetKey(string $path, string $profile, string $encoders, string $digest): string
    {
        return hash('sha256', "2\0" . $path . $profile . $encoders . $digest);
    }

    public function assetRecord(string $key, array $record): bool
    {
        if (!$this->digest($key)) {
            return false;
        }
        $parent = $this->paths->stateDirectory('assets/' . substr($key, 0, 2), true);
        return $parent !== null && $this->paths->saveJson($parent, $key . '.json', $record);
    }

    public function duplicates(string $profile, string $digest): array
    {
        if (!$this->digest($profile) || !$this->digest($digest)) {
            return [];
        }
        $parent = $this->paths->stateDirectory('duplicates/' . substr($digest, 0, 2));
        return $this->paths->readJson($parent, $profile . '-' . $digest . '.json');
    }

    /**
     * Read a bounded number of index records. The cursor identifies the next offset in the current shard.
     *
     * @return iterable<array{entry: array, cursor: string, key: string}>
     */
    public function walk(string $type, string $cursor, int $limit): iterable
    {
        if (!in_array($type, ['index', 'assets'], true)) {
            return;
        }
        $shard = $offset = 0;
        if (preg_match('/^([a-f0-9]{2}):([0-9]{1,6})$/D', $cursor, $parts)) {
            $shard = (int) hexdec($parts[1]);
            $offset = (int) $parts[2];
        }
        for (; $shard < 256; $shard++, $offset = 0) {
            $prefix = sprintf('%02x', $shard);
            $parent = $this->paths->stateDirectory($type . '/' . $prefix);
            if ($parent === null) {
                continue;
            }
            try {
                $iterator = new FilesystemIterator($parent, FilesystemIterator::SKIP_DOTS);
                $iterator->seek($offset);
            } catch (RuntimeException) {
                continue;
            }
            while ($iterator->valid()) {
                $name = $iterator->getFilename();
                $record = preg_match('/^[a-f0-9]{64}\.json$/D', $name) && str_starts_with($name, $prefix)
                    ? $this->paths->readJson($parent, $name) : [];
                yield ['entry' => $record, 'cursor' => $prefix . ':' . ++$offset, 'key' => substr($name, 0, 64)];
                if (--$limit < 1) {
                    return;
                }
                $iterator->next();
            }
        }
    }

    /** @return array<string, string> */
    public function files(array $entry): array
    {
        $files = [];
        if (is_string($entry['fallback'] ?? null)) {
            $files['original'] = $entry['fallback'];
        }
        $width = $entry['width'] ?? 0;
        foreach (['image/avif', 'image/webp'] as $type) {
            $path = $entry['sources'][$type][$width] ?? null;
            if (is_string($path)) {
                $files[$type] = $path;
            }
        }
        return $files;
    }

    private function writeOwnership(array $entry): bool
    {
        if (!isset($entry['asset'])) {
            return true;
        }
        $files = array_values($this->files($entry));
        if (is_string($entry['placeholder'] ?? null)) {
            $files[] = $entry['placeholder'];
        }
        foreach ($entry['sources'] as $set) {
            $files = array_merge($files, array_values($set));
        }
        if ($files === []) {
            return true;
        }
        return $this->assetRecord($entry['asset'], [
            'path' => $entry['path'],
            'profile' => $entry['profile'],
            'encoders' => $entry['encoders'],
            'digest' => $entry['digest'],
            'files' => array_values(array_unique($files)),
            'stale_at' => 0,
        ]);
    }

    private function writeDuplicate(array $entry): bool
    {
        if (!isset($entry['digest'])) {
            return true;
        }
        $digest = $entry['digest'];
        $profile = $entry['profile'];
        $parent = $this->paths->stateDirectory('duplicates/' . substr($digest, 0, 2), true);
        if ($parent === null) {
            return false;
        }
        $known = array_values(array_filter($this->duplicates($profile, $digest), 'is_string'));
        $path = $entry['path'];
        if (in_array($path, $known, true)) {
            return true;
        }
        return $this->paths->saveJson($parent, $profile . '-' . $digest . '.json', array_slice([$path, ...$known], 0, 16));
    }

    private function digest(string $value): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    public function signature(string $file): ?array
    {
        clearstatcache(true, $file);
        $stat = @lstat($file);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }
        return $this->fromStat($stat);
    }

    public function fromStat(array $stat): array
    {
        return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
    }

    private function key(string $path, string $profile): string
    {
        return hash('sha256', $profile . '/' . $path);
    }
}
