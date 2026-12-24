<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Asset;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use RuntimeException;

final class Storage
{
    private const DIRECTORY = 'kramkit-pagespeed';
    private const FILE = 'bundles.json';
    public const MAX_ASSET_BYTES = 8388608;

    public function __construct(
        private readonly DirectoryList $directories,
        private readonly StorageInterface $deploymentStorage
    ) {
    }

    public function deployment(): string
    {
        $version = $this->deploymentStorage->load();
        return is_string($version) ? trim($version) : '';
    }

    public function readPlan(string $path): string
    {
        if (str_contains($path, "\0") || preg_match('~\A[a-z][a-z0-9+.-]*://~i', $path)) {
            throw new RuntimeException('Provide a local file path for the bundle manifest.');
        }
        $local = realpath($path);
        if ($local === false || !is_file($local) || !is_readable($local)) {
            throw new RuntimeException('The bundle manifest is not a readable local file.');
        }
        return $this->read($local, Manifest::MAX_BYTES);
    }

    public function readBuiltPlan(): ?string
    {
        $directory = $this->planDirectory(false);
        if ($directory === null) {
            return null;
        }
        $file = $directory . '/' . self::FILE;
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        return $this->read($file, Manifest::MAX_BYTES);
    }

    public function readInput(string $relative): string
    {
        $path = $this->assetLocation($relative);
        if (!is_file($path) || realpath($path) !== $path) {
            throw new RuntimeException('Deploy a regular static file before building: ' . $relative);
        }
        return $this->read($path, self::MAX_ASSET_BYTES);
    }

    public function isPublished(string $relative): bool
    {
        $path = $this->assetLocation($relative);
        return is_file($path) && is_readable($path) && realpath($path) === $path;
    }

    public function publishAsset(string $relative, string $contents): void
    {
        $path = $this->assetLocation($relative);
        if (!file_exists($path) && !is_link($path)) {
            $this->publish($path, $contents, false);
        }
        if (!$this->isPublished($relative) || hash_file('sha256', $path) !== hash('sha256', $contents)) {
            throw new RuntimeException('An existing bundle does not match the generated contents: ' . $relative);
        }
    }

    public function publishPlan(string $json): void
    {
        $directory = $this->planDirectory(true);
        if ($directory === null) {
            throw new RuntimeException('The bundle manifest directory cannot be used.');
        }
        $this->publish($directory . '/' . self::FILE, $json, true);
    }

    private function assetLocation(string $relative): string
    {
        $root = realpath($this->directories->getPath(DirectoryList::STATIC_VIEW));
        $directory = $root . '/' . dirname($relative);
        if ($root === false || !is_dir($directory) || realpath($directory) !== $directory) {
            throw new RuntimeException('The deployed static directory cannot be used: ' . dirname($relative));
        }
        return $directory . '/' . basename($relative);
    }

    private function planDirectory(bool $create): ?string
    {
        $root = realpath($this->directories->getPath(DirectoryList::VAR_DIR));
        $path = $root . '/' . self::DIRECTORY;
        if ($root === false || is_link($path)) {
            if ($create) {
                throw new RuntimeException('The bundle manifest directory cannot be used.');
            }
            return null;
        }
        if ($create && !is_dir($path) && !@mkdir($path, 0755) && !is_dir($path)) {
            throw new RuntimeException('Could not create the bundle manifest directory.');
        }
        return is_dir($path) && realpath($path) === $path ? $path : null;
    }

    private function read(string $path, int $limit): string
    {
        $contents = @file_get_contents($path, false, null, 0, $limit + 1);
        if ($contents === false || strlen($contents) > $limit) {
            throw new RuntimeException('Could not read the file within the size limit: ' . basename($path));
        }
        return $contents;
    }

    private function publish(string $path, string $contents, bool $replace): void
    {
        $directory = dirname($path);
        $temp = @tempnam($directory, '.bundle-');
        if ($temp === false) {
            throw new RuntimeException('Could not create a temporary bundle file.');
        }
        try {
            if (dirname($temp) !== $directory
                || @file_put_contents($temp, $contents) !== strlen($contents)
                || !@chmod($temp, 0644)
            ) {
                throw new RuntimeException('Could not write the bundle file: ' . basename($path));
            }
            if ($replace) {
                if (is_link($path) || !@rename($temp, $path)) {
                    throw new RuntimeException('Could not publish the bundle manifest.');
                }
            } elseif (!@link($temp, $path) && !is_file($path)) {
                throw new RuntimeException('Could not publish the bundle asset: ' . basename($path));
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
