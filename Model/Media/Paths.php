<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use Magento\Framework\App\Filesystem\DirectoryList;

class Paths
{
    public const OUTPUT = 'kramkit-pagespeed';
    private const STATE = 'kramkit-pagespeed/media';
    private const MAX_JSON_BYTES = 65536;

    public function __construct(private readonly DirectoryList $directories)
    {
    }

    public static function validRelative(string $path): bool
    {
        if ($path === '' || strlen($path) > 1024 || !preg_match('//u', $path)
            || preg_match('~[\x00-\x1f\x7f\\\\:]~', $path)
        ) {
            return false;
        }
        $parts = explode('/', $path);
        if (count($parts) > 24) {
            return false;
        }
        foreach ($parts as $part) {
            if ($part === '' || $part[0] === '.') {
                return false;
            }
        }
        return true;
    }

    public function sourceDirectory(string $relative): ?string
    {
        return $this->directory(DirectoryList::MEDIA, $relative);
    }

    public function source(string $relative): ?string
    {
        if (!self::validRelative($relative)) {
            return null;
        }
        $parent = $this->sourceDirectory(dirname($relative));
        return $this->regularFile($parent, basename($relative));
    }

    public function variant(string $relative): ?string
    {
        if (!preg_match('~^' . self::OUTPUT . '/[a-f0-9]{2}/[a-f0-9]{64}-(\d{1,4})\.(avif|webp|jpg|png|gif)$~D', $relative)) {
            return null;
        }
        $parent = $this->directory(DirectoryList::MEDIA, dirname($relative));
        return $this->regularFile($parent, basename($relative));
    }

    public function variantDestination(string $digest, int $width, string $format): string
    {
        return self::OUTPUT . '/' . substr($digest, 0, 2) . '/' . $digest . '-' . $width . '.' . $format;
    }

    public function outputDirectory(string $relative): ?string
    {
        return $this->directory(DirectoryList::MEDIA, dirname($relative), true);
    }

    public function stateDirectory(string $relative, bool $create = false): ?string
    {
        return $this->directory(DirectoryList::VAR_DIR, rtrim(self::STATE . '/' . $relative, '/'), $create);
    }

    /** @return resource|false */
    public function openWriterLock(string $state)
    {
        $file = $state . '/batch.lock';
        clearstatcache(true, $file);
        return is_link($file) || (file_exists($file) && !is_file($file)) ? false : @fopen($file, 'c+b');
    }

    public function mediaAvailable(): bool
    {
        return is_dir($this->directories->getPath(DirectoryList::MEDIA));
    }

    public function readJson(?string $parent, string $name): array
    {
        $path = $this->regularFile($parent, $name);
        $raw = $path === null ? false : @file_get_contents($path, false, null, 0, self::MAX_JSON_BYTES + 1);
        if ($raw === false || strlen($raw) > self::MAX_JSON_BYTES) {
            return [];
        }
        $value = json_decode($raw, true, 32);
        return is_array($value) ? $value : [];
    }

    public function saveJson(string $parent, string $name, array $value): bool
    {
        $target = $parent . '/' . $name;
        $payload = json_encode($value, JSON_THROW_ON_ERROR);
        $temp = $this->temporaryFile($parent, 0600);
        if ($temp === null) {
            return false;
        }
        [$file, $handle] = $temp;
        try {
            $written = fwrite($handle, $payload);
            return $written === strlen($payload) && fflush($handle) && @chmod($file, 0640)
                && !is_link($target) && @rename($file, $target);
        } finally {
            fclose($handle);
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array{string, resource}|null
     */
    public function temporaryFile(string $parent, int $mode): ?array
    {
        $file = $parent . '/.tmp-' . bin2hex(random_bytes(12));
        $handle = @fopen($file, 'x+b');
        if ($handle === false) {
            return null;
        }
        if (!@chmod($file, $mode)) {
            fclose($handle);
            @unlink($file);
            return null;
        }
        return [$file, $handle];
    }

    public function regularFile(?string $parent, string $name): ?string
    {
        if ($parent === null) {
            return null;
        }
        $file = $parent . '/' . $name;
        clearstatcache(true, $file);
        return !is_link($file) && is_file($file) ? $file : null;
    }

    private function directory(string $base, string $relative, bool $create = false): ?string
    {
        if (!self::validRelative($relative)) {
            return null;
        }
        $root = realpath($this->directories->getPath($base));
        if ($root === false) {
            return null;
        }

        $path = $root;
        foreach (explode('/', $relative) as $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            if (is_link($path)) {
                return null;
            }
            if (!is_dir($path) && (!$create
                || (!@mkdir($path, $base === DirectoryList::VAR_DIR ? 0750 : 0755) && !is_dir($path)))
            ) {
                return null;
            }
            if (is_link($path)) {
                return null;
            }
        }
        return $path;
    }
}
