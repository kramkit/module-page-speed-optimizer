<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use DomainException;

final class Publisher
{
    public const MAX_FILES = 25;
    private const CACHE_CONTROL = 'public, max-age=31536000, immutable';
    private const IMAGE_TYPES = [
        'avif' => IMAGETYPE_AVIF,
        'webp' => IMAGETYPE_WEBP,
        'jpg' => IMAGETYPE_JPEG,
        'png' => IMAGETYPE_PNG,
        'gif' => IMAGETYPE_GIF,
    ];

    public function __construct(private readonly Paths $paths, private readonly Index $index)
    {
    }

    /**
     * A null client performs local verification only.
     *
     * @param list<string> $files
     * @return list<array{key: string, status: string, bytes?: int, reason?: string, http_status?: int}>
     */
    public function publish(array $files, string $bucket, string $prefix, ?S3Client $client = null): array
    {
        $this->validateDestination($bucket, $prefix);
        if ($files === [] || count($files) > self::MAX_FILES) {
            throw new DomainException('Supply between 1 and ' . self::MAX_FILES . ' generated paths.');
        }

        $selected = [];
        foreach ($files as $relative) {
            if (!is_string($relative) || !preg_match(
                '~^' . Paths::OUTPUT . '/[a-f0-9]{2}/([a-f0-9]{64})-([1-9][0-9]{0,3})\.(avif|webp|jpg|png|gif)$~D',
                $relative,
                $parts
            ) || $this->paths->variantDestination($parts[1], (int) $parts[2], $parts[3]) !== $relative) {
                throw new DomainException('Use canonical generated paths relative to pub/media.');
            }
            $selected[$relative] = [$parts[1], (int) $parts[2], $parts[3]];
        }

        if ($client !== null) {
            $this->requireConditionalWrites($client);
        }

        $results = [];
        foreach ($selected as $relative => [$assetKey, $width, $extension]) {
            $key = $prefix === '' ? $relative : $prefix . '/' . $relative;
            $snapshot = $this->snapshot($relative, $assetKey, $width, $extension);
            if (isset($snapshot['reason'])) {
                $results[] = ['key' => $key, 'status' => 'error', 'reason' => $snapshot['reason']];
                continue;
            }

            $result = $client === null ? ['status' => 'planned'] : $this->upload($client, $bucket, $key, $snapshot);
            $results[] = ['key' => $key, 'bytes' => strlen($snapshot['bytes'])] + $result;
            unset($snapshot);
        }
        return $results;
    }

    private function validateDestination(string $bucket, string $prefix): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket)
            || str_contains($bucket, '..') || filter_var($bucket, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || str_starts_with($bucket, 'xn--') || str_starts_with($bucket, 'sthree-')
            || preg_match('/(?:-s3alias|--ol-s3|\.mrap|--x-s3|--table-s3)$/D', $bucket)) {
            throw new DomainException('Supply an AWS S3 general-purpose bucket name.');
        }
        if ($prefix !== '' && (strlen($prefix) > 512 || !preg_match(
            '~^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)*$~D',
            $prefix
        ))) {
            throw new DomainException('Supply a relative S3 prefix with no leading or trailing slash.');
        }
    }

    private function requireConditionalWrites(S3Client $client): void
    {
        $put = $client->getApi()->getOperation('PutObject')->getInput();
        $head = $client->getApi()->getOperation('HeadObject');
        if (!$put->hasMember('IfNoneMatch') || !$put->hasMember('ChecksumSHA256')
            || !$head->getInput()->hasMember('ChecksumMode') || !$head->getOutput()->hasMember('ChecksumSHA256')
        ) {
            throw new DomainException('Install an AWS SDK for PHP that supports conditional S3 writes and SHA-256 checksums.');
        }
    }

    private function snapshot(string $relative, string $assetKey, int $width, string $extension): array
    {
        $state = $this->paths->stateDirectory('');
        $lockPath = $this->paths->regularFile($state, 'batch.lock');
        $lock = $lockPath === null ? false : @fopen($lockPath, 'rb');
        if ($lock === false) {
            return ['reason' => 'media_state_unavailable'];
        }
        try {
            if (!flock($lock, LOCK_SH | LOCK_NB)) {
                return ['reason' => 'media_batch_busy'];
            }
            if (!$this->isCurrent($relative, $assetKey)) {
                return ['reason' => 'no_current_ownership'];
            }
            $bytes = $this->readImage($relative);
        } finally {
            fclose($lock);
        }

        $info = $bytes === null ? false : @getimagesizefromstring($bytes);
        if ($info === false || $info[0] !== $width || $info[1] < 1 || $info[2] !== self::IMAGE_TYPES[$extension]) {
            return ['reason' => 'invalid_generated_image'];
        }
        return ['bytes' => $bytes, 'mime' => $info['mime']];
    }

    private function isCurrent(string $relative, string $assetKey): bool
    {
        $state = $this->paths->stateDirectory('assets/' . substr($assetKey, 0, 2));
        $asset = $this->paths->readJson($state, $assetKey . '.json');
        if (($asset['stale_at'] ?? null) !== 0 || !is_string($asset['path'] ?? null)
            || !Paths::validRelative($asset['path'])
            || !is_array($asset['files'] ?? null) || !in_array($relative, $asset['files'], true)
        ) {
            return false;
        }
        foreach (['profile', 'encoders', 'digest'] as $field) {
            if (!is_string($asset[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $asset[$field])) {
                return false;
            }
        }
        if (Index::assetKey($asset['path'], $asset['profile'], $asset['encoders'], $asset['digest']) !== $assetKey) {
            return false;
        }

        $entry = $this->index->read($asset['path'], $asset['profile']);
        $source = $this->paths->source($asset['path']);
        $signature = $source === null ? null : $this->index->signature($source);
        return $signature !== null && ($entry['signature'] ?? null) === $signature
            && ($entry['asset'] ?? null) === $assetKey && $this->references($entry, $relative);
    }

    private function references(array $entry, string $relative): bool
    {
        if (($entry['fallback'] ?? null) === $relative || ($entry['placeholder'] ?? null) === $relative) {
            return true;
        }
        foreach (['image/avif', 'image/webp'] as $type) {
            $sources = $entry['sources'][$type] ?? null;
            if (is_array($sources) && in_array($relative, $sources, true)) {
                return true;
            }
        }
        return false;
    }

    private function readImage(string $relative): ?string
    {
        $file = $this->paths->variant($relative);
        $signature = $file === null ? null : $this->index->signature($file);
        if ($signature === null || $signature['size'] < 1 || $signature['size'] > ImageInfo::MAX_BYTES) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $opened = fstat($handle);
            if ($opened === false || $this->index->fromStat($opened) !== $signature) {
                return null;
            }
            $bytes = stream_get_contents($handle, ImageInfo::MAX_BYTES + 1);
            return $bytes !== false && strlen($bytes) === $signature['size']
                && $this->paths->variant($relative) === $file && $this->index->signature($file) === $signature
                ? $bytes : null;
        } finally {
            fclose($handle);
        }
    }

    private function upload(S3Client $client, string $bucket, string $key, array $image): array
    {
        $object = ['Bucket' => $bucket, 'Key' => $key];
        $checksum = base64_encode(hash('sha256', $image['bytes'], true));
        $length = strlen($image['bytes']);
        try {
            $result = $client->putObject($object + [
                'IfNoneMatch' => '*',
                'ChecksumSHA256' => $checksum,
                'ContentLength' => $length,
                'ContentType' => $image['mime'],
                'CacheControl' => self::CACHE_CONTROL,
                'Body' => $image['bytes'],
            ]);
            return $result['ChecksumSHA256'] === $checksum ? ['status' => 'uploaded'] : [
                'status' => 'error', 'reason' => 'upload_unverified',
            ];
        } catch (AwsException $error) {
            if ($error->getStatusCode() === 409) {
                return ['status' => 'error', 'reason' => 'concurrent_write_retry', 'http_status' => 409];
            }
            if ($error->getStatusCode() !== 412) {
                return $this->awsError('s3_write_failed', $error);
            }
        }

        try {
            $existing = $client->headObject($object + ['ChecksumMode' => 'ENABLED']);
        } catch (AwsException $error) {
            return $this->awsError('existing_object_unverified', $error);
        }
        if ($existing['ChecksumSHA256'] !== $checksum || $existing['ContentLength'] !== $length
            || $existing['ContentType'] !== $image['mime'] || $existing['ContentEncoding'] !== null
        ) {
            return ['status' => 'conflict', 'reason' => 'existing_object_mismatch'];
        }
        return ['status' => 'present'];
    }

    private function awsError(string $reason, AwsException $error): array
    {
        $result = ['status' => 'error', 'reason' => $reason];
        if ($error->getStatusCode() !== null) {
            $result['http_status'] = $error->getStatusCode();
        }
        return $result;
    }
}
