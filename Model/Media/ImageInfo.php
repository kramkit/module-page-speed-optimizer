<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

class ImageInfo
{
    public const MAX_BYTES = 16 * 1024 * 1024;
    private const MAX_PIXELS = 12000000;
    private const MAX_SIDE = 8192;

    public function inspect(string $bytes, string $extension): ?array
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1
            || max($size[0], $size[1]) > self::MAX_SIDE || $size[0] * $size[1] > self::MAX_PIXELS
        ) {
            return null;
        }

        $format = match ($size[2]) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            default => '',
        };
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }
        if ($format !== $extension || !$this->canReencode($bytes, $format, $size)) {
            return null;
        }
        return ['width' => $size[0], 'height' => $size[1], 'format' => $format];
    }

    private function canReencode(string $bytes, string $format, array $size): bool
    {
        return match ($format) {
            'jpg' => ($size['channels'] ?? 3) !== 4 && $this->jpegCanReencode($bytes),
            'png' => $this->pngCanReencode($bytes),
            'gif' => $this->staticGif($bytes),
            default => false,
        };
    }

    private function jpegCanReencode(string $bytes): bool
    {
        $position = 2;
        $length = strlen($bytes);
        while ($position + 3 < $length && $bytes[$position] === "\xff") {
            if ($bytes[$position + 1] === "\xff") {
                $position++;
                continue;
            }

            $marker = ord($bytes[$position + 1]);
            if ($marker === 0xda) {
                return true;
            }
            $lengthOfSegment = unpack('n', $bytes, $position + 2)[1];
            if ($lengthOfSegment < 2 || $position + 2 + $lengthOfSegment > $length) {
                return false;
            }
            $position += 4;
            if ($marker === 0xe2 && $lengthOfSegment >= 14 && substr($bytes, $position, 12) === "ICC_PROFILE\0") {
                return false;
            }
            if ($marker === 0xe1 && $lengthOfSegment >= 8 && substr($bytes, $position, 6) === "Exif\0\0"
                && !$this->normalOrientation(substr($bytes, $position + 6, $lengthOfSegment - 8))
            ) {
                return false;
            }
            $position += $lengthOfSegment - 2;
        }
        return false;
    }

    private function normalOrientation(string $tiff): bool
    {
        if (strlen($tiff) < 8) {
            return false;
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return false;
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        if (unpack($short, $tiff, 2)[1] !== 42) {
            return false;
        }
        $offset = unpack($long, $tiff, 4)[1];
        if ($offset < 8 || $offset + 2 > strlen($tiff)) {
            return false;
        }

        $count = unpack($short, $tiff, $offset)[1];
        $offset += 2;
        if ($offset + 12 * $count > strlen($tiff)) {
            return false;
        }
        for ($entry = 0; $entry < $count; $entry++, $offset += 12) {
            $tag = unpack($short . 'tag/' . $short . 'type/' . $long . 'count/' . $short . 'value', $tiff, $offset);
            if ($tag['tag'] === 0x0112) {
                return $tag['type'] === 3 && $tag['count'] === 1 && $tag['value'] === 1;
            }
        }
        return true;
    }

    private function pngCanReencode(string $bytes): bool
    {
        if (strlen($bytes) < 33 || ord($bytes[24]) === 16) {
            return false;
        }
        $position = 8;
        $end = strlen($bytes);
        while ($position + 12 <= $end) {
            $length = unpack('N', $bytes, $position)[1];
            $type = substr($bytes, $position + 4, 4);
            $position += 12 + $length;
            if ($position > $end || in_array($type, ['acTL', 'fcTL', 'fdAT', 'eXIf', 'iCCP'], true)) {
                return false;
            }
            if ($type === 'IEND') {
                return true;
            }
        }
        return false;
    }

    private function staticGif(string $bytes): bool
    {
        if (strlen($bytes) < 14 || !in_array(substr($bytes, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            return false;
        }
        $position = 13 + $this->colorTableBytes(ord($bytes[10]));
        $end = strlen($bytes);
        $frames = 0;
        while ($position < $end) {
            $block = ord($bytes[$position++]);
            if ($block === 0x3b) {
                return $frames === 1;
            }
            if ($block === 0x2c) {
                if (++$frames > 1 || $position + 9 >= $end) {
                    return false;
                }
                // A cropped or offset frame does not have the same canvas as GD's decoded image.
                if (substr($bytes, $position, 4) !== "\0\0\0\0"
                    || substr($bytes, $position + 4, 4) !== substr($bytes, 6, 4)
                ) {
                    return false;
                }
                $position += 10 + $this->colorTableBytes(ord($bytes[$position + 8]));
            } elseif ($block === 0x21) {
                if ($position >= $end || ord($bytes[$position++]) === 0x01) {
                    return false;
                }
            } else {
                return false;
            }

            while ($position < $end && $bytes[$position] !== "\0") {
                $position += 1 + ord($bytes[$position]);
            }
            $position++;
        }
        return false;
    }

    private function colorTableBytes(int $packed): int
    {
        return ($packed & 0x80) === 0 ? 0 : 3 * (2 << ($packed & 7));
    }
}
