<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use GdImage;

class Processor
{
    private const MODERN_MIME = ['avif' => 'image/avif', 'webp' => 'image/webp'];
    private const TYPES = [
        'avif' => IMAGETYPE_AVIF,
        'webp' => IMAGETYPE_WEBP,
        'jpg' => IMAGETYPE_JPEG,
        'png' => IMAGETYPE_PNG,
        'gif' => IMAGETYPE_GIF,
    ];

    public function __construct(
        private readonly Paths $paths,
        private readonly Index $index,
        private readonly ImageInfo $probe
    ) {
    }

    public function available(): bool
    {
        return function_exists('imagecreatefromstring');
    }

    public function encoders(): string
    {
        return hash('sha256', json_encode([PHP_VERSION, gd_info(), ini_get('memory_limit')], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{entry: array, generated: int, saved_bytes: int, error: bool}
     */
    public function process(
        string $relative,
        string $file,
        array $signature,
        array $settings,
        string $encoders,
        bool $dryRun
    ): array {
        $entry = [
            'signature' => $signature,
            'encoders' => $encoders,
            'sources' => [],
            'blur' => !empty($settings['blur']),
        ];
        $result = ['entry' => $entry, 'generated' => 0, 'saved_bytes' => 0, 'error' => false];
        $size = $signature['size'];
        if ($size < 1 || $size > ImageInfo::MAX_BYTES) {
            return $result;
        }

        $bytes = $this->readSource($file, $signature);
        if ($bytes === null) {
            $result['error'] = true;
            return $result;
        }
        $info = $this->probe->inspect($bytes, strtolower(pathinfo($file, PATHINFO_EXTENSION)));
        if ($info === null || !$this->hasDecodeMemory($info, $size)) {
            return $result;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false || imagesx($image) !== $info['width'] || imagesy($image) !== $info['height']) {
            return $result;
        }
        $digest = hash('sha256', $bytes);
        $key = Index::assetKey($relative, $settings['id'], $encoders, $digest);
        unset($bytes);
        $entry['digest'] = $digest;
        $entry['asset'] = $key;
        $entry['width'] = $info['width'];
        $entry['height'] = $info['height'];
        $quality = $settings['quality'];
        $width = $info['width'];

        if (in_array('original', $settings['formats'], true)) {
            $candidate = $this->encode($image, $info['format'], $key, $quality, $size, $dryRun);
            $result = $this->record($result, $candidate, $size);
            if ($candidate['path'] !== '') {
                $entry['fallback'] = $candidate['path'];
            }
        }

        $modern = [];
        foreach (array_intersect_key(self::MODERN_MIME, array_flip($settings['formats'])) as $format => $mime) {
            if (!function_exists('image' . $format)) {
                continue;
            }
            if (!imageistruecolor($image) && !@imagepalettetotruecolor($image)) {
                $result['error'] = true;
                break;
            }
            $candidate = $this->encode($image, $format, $key, $quality, $size, $dryRun);
            $result = $this->record($result, $candidate, $size);
            if ($candidate['path'] !== '') {
                $entry['sources'][$mime][$width] = $candidate['path'];
                $modern[$format] = $mime;
            }
        }
        foreach ($settings['widths'] as $targetWidth) {
            if ($modern === [] || $targetWidth >= $width) {
                break;
            }
            $scaled = $this->resize($image, $targetWidth);
            if ($scaled === null) {
                $result['error'] = true;
                break;
            }
            foreach ($modern as $format => $mime) {
                $candidate = $this->encode($scaled, $format, $key, $quality, $size, $dryRun);
                $result = $this->record($result, $candidate, $size);
                if ($candidate['path'] !== '') {
                    $entry['sources'][$mime][$targetWidth] = $candidate['path'];
                }
            }
        }

        if (!empty($settings['blur']) && max($width, $info['height']) > 24) {
            $scale = 24 / max($width, $info['height']);
            $previewWidth = max(1, (int) round($width * $scale));
            $placeholder = $previewWidth < $width
                ? $this->resize($image, $previewWidth, max(1, (int) round($info['height'] * $scale))) : null;
            if ($placeholder !== null) {
                $candidate = $this->encode($placeholder, 'png', $key, $quality, min($size, 4097), $dryRun);
                $result = $this->record($result, $candidate, $candidate['bytes']);
                if ($candidate['path'] !== '') {
                    $entry['placeholder'] = $candidate['path'];
                }
            }
        }

        foreach ($entry['sources'] as &$pathByWidth) {
            ksort($pathByWidth, SORT_NUMERIC);
        }
        unset($pathByWidth);
        $result['entry'] = $entry;
        if ($this->index->signature($file) !== $signature) {
            $result['error'] = true;
        }

        return $result;
    }

    private function readSource(string $file, array $signature): ?string
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $before = fstat($handle);
            if ($before === false || $this->index->fromStat($before) !== $signature) {
                return null;
            }
            $bytes = stream_get_contents($handle, ImageInfo::MAX_BYTES + 1);
            $after = fstat($handle);
            return $bytes !== false && strlen($bytes) === $signature['size'] && $after !== false
                && $this->index->fromStat($after) === $signature ? $bytes : null;
        } finally {
            fclose($handle);
        }
    }

    private function hasDecodeMemory(array $info, int $size): bool
    {
        $setting = trim(ini_get('memory_limit') ?: '-1');
        if ($setting === '-1') {
            return true;
        }
        $factor = match (strtolower(substr($setting, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        $budget = (int) $setting * $factor;
        $estimated = $info['width'] * $info['height'] * 12 + $size * 2 + 8 * 1024 ** 2;
        return memory_get_usage(true) + $estimated < $budget;
    }

    private function resize(GdImage $source, int $width, ?int $height = null): ?GdImage
    {
        $height ??= max(1, (int) round(imagesy($source) * $width / imagesx($source)));
        $image = @imagecreatetruecolor($width, $height);
        if ($image === false) {
            return null;
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);
        return imagecopyresampled(
            $image,
            $source,
            0,
            0,
            0,
            0,
            $width,
            $height,
            imagesx($source),
            imagesy($source)
        ) ? $image : null;
    }

    private function encode(
        GdImage $image,
        string $format,
        string $key,
        int $quality,
        int $originalSize,
        bool $dryRun
    ): array {
        $relative = $this->paths->variantDestination($key, imagesx($image), $format);
        $empty = ['path' => '', 'bytes' => 0, 'new' => false, 'error' => false];
        $existing = $this->paths->variant($relative);
        if ($existing !== null) {
            $size = @filesize($existing);
            return $size !== false && $size > 0 && $size < $originalSize
                ? ['path' => $relative, 'bytes' => $size, 'new' => false, 'error' => false]
                : array_replace($empty, ['error' => true]);
        }

        $parent = $dryRun ? null : $this->paths->outputDirectory($relative);
        $temporary = $parent === null ? null : $this->paths->temporaryFile($parent, 0600);
        $handle = $dryRun ? tmpfile() : ($temporary[1] ?? false);
        if ($handle === false) {
            return array_replace($empty, ['error' => true]);
        }

        $file = $temporary[0] ?? stream_get_meta_data($handle)['uri'];
        try {
            if (!$this->writeImage($image, $handle, $format, $quality) || !fflush($handle)) {
                return array_replace($empty, ['error' => true]);
            }
            clearstatcache(true, $file);
            $size = @filesize($file);
            if ($size === false || $size === 0) {
                return array_replace($empty, ['error' => true]);
            }
            if ($size >= $originalSize) {
                return $empty;
            }
            $probe = @getimagesize($file);
            if ($probe === false || $probe[0] !== imagesx($image) || $probe[1] !== imagesy($image)
                || $probe[2] !== self::TYPES[$format]
            ) {
                return array_replace($empty, ['error' => true]);
            }
            if (!$dryRun && (!@chmod($file, 0644) || !@link($file, $parent . '/' . basename($relative)))) {
                return array_replace($empty, ['error' => true]);
            }
            return ['path' => $relative, 'bytes' => $size, 'new' => true, 'error' => false];
        } finally {
            fclose($handle);
            if ($temporary !== null) {
                @unlink($file);
            }
        }
    }

    private function writeImage(GdImage $image, mixed $handle, string $format, int $quality): bool
    {
        if ($format === 'jpg') {
            imageinterlace($image, true);
            return @imagejpeg($image, $handle, $quality);
        }
        if ($format === 'gif') {
            return @imagegif($image, $handle);
        }
        imagesavealpha($image, true);
        return match ($format) {
            'png' => @imagepng($image, $handle, 9),
            'avif' => @imageavif($image, $handle, $quality, 7),
            'webp' => @imagewebp($image, $handle, $quality),
        };
    }

    private function record(array $result, array $candidate, int $originalSize): array
    {
        $result['error'] = $result['error'] || $candidate['error'];
        if ($candidate['new']) {
            $result['generated']++;
            $result['saved_bytes'] += $originalSize - $candidate['bytes'];
        }
        return $result;
    }
}
