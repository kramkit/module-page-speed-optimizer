<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Media;

use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use DomainException;
use GuzzleHttp\Psr7\Response;
use KramKit\PageSpeedOptimizer\Model\Media\Index;
use KramKit\PageSpeedOptimizer\Model\Media\Paths;
use KramKit\PageSpeedOptimizer\Model\Media\Publisher;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;

final class PublisherTest extends TestCase
{
    private const BUCKET = 'store-media-example';
    private const SOURCE = 'wysiwyg/café.png';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==';

    private string $root;
    private string $path;
    private string $file;
    private string $bytes;
    private Publisher $publisher;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/media-publication-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/var', 0755, true);
        mkdir($this->root . '/pub/media/wysiwyg', 0755, true);

        $paths = new Paths(new DirectoryList($this->root));
        $index = new Index($paths);
        $this->publisher = new Publisher($paths, $index);
        $state = $paths->stateDirectory('', true);
        fclose($paths->openWriterLock($state));
        $this->bytes = base64_decode(self::PNG, true);
        $source = $this->root . '/pub/media/' . self::SOURCE;
        file_put_contents($source, $this->bytes . 'source');
        $profile = str_repeat('a', 64);
        $encoders = str_repeat('b', 64);
        $digest = hash_file('sha256', $source);
        $asset = Index::assetKey(self::SOURCE, $profile, $encoders, $digest);
        $this->path = $paths->variantDestination($asset, 1, 'png');
        $this->file = $paths->outputDirectory($this->path) . '/' . basename($this->path);
        file_put_contents($this->file, $this->bytes);
        self::assertTrue($index->write(self::SOURCE, $profile, [
            'asset' => $asset,
            'encoders' => $encoders,
            'digest' => $digest,
            'signature' => $index->signature($source),
            'fallback' => $this->path,
            'width' => 1,
            'height' => 1,
            'sources' => [],
        ]));
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isLink() || !$item->isDir() ? unlink($item->getPathname()) : rmdir($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testDryRunPreservesTheMediaOriginPath(): void
    {
        self::assertSame(
            [['key' => 'store/media/' . $this->path, 'bytes' => strlen($this->bytes), 'status' => 'planned']],
            $this->publisher->publish([$this->path, $this->path], self::BUCKET, 'store/media')
        );
        self::assertSame($this->bytes, file_get_contents($this->file));
    }

    public function testRejectsUnownedCanonicalFilesAndChangedSources(): void
    {
        $unowned = 'kramkit-pagespeed/99/' . str_repeat('9', 64) . '-1.png';
        mkdir(dirname($this->root . '/pub/media/' . $unowned));
        file_put_contents($this->root . '/pub/media/' . $unowned, $this->bytes);
        file_put_contents($this->root . '/pub/media/' . self::SOURCE, 'changed');

        $results = $this->publisher->publish([$unowned, $this->path], self::BUCKET, '');
        self::assertSame(['no_current_ownership', 'no_current_ownership'], array_column($results, 'reason'));
    }

    public function testRejectsSymlinkAndMismatchedImage(): void
    {
        unlink($this->file);
        symlink($this->root . '/pub/media/' . self::SOURCE, $this->file);
        $result = $this->publisher->publish([$this->path], self::BUCKET, '')[0];
        self::assertSame('invalid_generated_image', $result['reason']);

        unlink($this->file);
        file_put_contents($this->file, 'invalid image');
        $result = $this->publisher->publish([$this->path], self::BUCKET, '')[0];
        self::assertSame('invalid_generated_image', $result['reason']);
    }

    public function testRefusesToReadDuringABatch(): void
    {
        $lock = fopen($this->root . '/var/kramkit-pagespeed/media/batch.lock', 'rb');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $result = $this->publisher->publish([$this->path], self::BUCKET, '')[0];
            self::assertSame('media_batch_busy', $result['reason']);
        } finally {
            fclose($lock);
        }
    }

    public function testRejectsTraversalInFileSelection(): void
    {
        $this->expectException(DomainException::class);
        $this->publisher->publish([$this->path, 'kramkit-pagespeed/../wysiwyg/private.png'], self::BUCKET, '');
    }

    public function testRejectsTraversalInTheDestinationPrefix(): void
    {
        $this->expectException(DomainException::class);
        $this->publisher->publish([$this->path], self::BUCKET, 'media/../private');
    }

    public function testSendsSingleConditionalPutWithImageTypeAndChecksum(): void
    {
        $this->requireSdk();
        $checksum = $this->checksum();
        $handler = new MockHandler([new Result(['ChecksumSHA256' => $checksum])]);
        $result = $this->publisher->publish([$this->path], self::BUCKET, 'media', $this->client($handler))[0];
        $request = $handler->getLastRequest();

        self::assertSame('uploaded', $result['status']);
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/media/' . $this->path, $request->getUri()->getPath());
        self::assertSame('*', $request->getHeaderLine('If-None-Match'));
        self::assertSame($checksum, $request->getHeaderLine('x-amz-checksum-sha256'));
        self::assertSame('image/png', $request->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $request->getHeaderLine('Cache-Control'));
        self::assertFalse($request->hasHeader('x-amz-acl'));
        self::assertSame($this->bytes, (string) $request->getBody());
    }

    public function testConfirmsAnExistingObjectWithTheServiceChecksum(): void
    {
        $this->requireSdk();
        $handler = new MockHandler([$this->putError(412), new Result([
            'ChecksumSHA256' => $this->checksum(),
            'ContentLength' => strlen($this->bytes),
            'ContentType' => 'image/png',
        ])]);
        $result = $this->publisher->publish([$this->path], self::BUCKET, '', $this->client($handler))[0];
        self::assertSame('present', $result['status']);
        self::assertSame('HEAD', $handler->getLastRequest()->getMethod());
        self::assertSame('ENABLED', $handler->getLastRequest()->getHeaderLine('x-amz-checksum-mode'));
        self::assertCount(0, $handler);
    }

    public function testReportsAnExistingObjectWithoutChecksumAsConflict(): void
    {
        $this->requireSdk();
        $handler = new MockHandler([$this->putError(412), new Result([
            'ContentLength' => strlen($this->bytes),
            'ContentType' => 'image/png',
            'ETag' => md5($this->bytes),
        ])]);
        $result = $this->publisher->publish([$this->path], self::BUCKET, '', $this->client($handler))[0];
        self::assertSame('conflict', $result['status']);
        self::assertSame('existing_object_mismatch', $result['reason']);
        self::assertCount(0, $handler);
    }

    public function testReturnsAnExplicitRetryForAConcurrentWrite(): void
    {
        $this->requireSdk();
        $handler = new MockHandler([$this->putError(409)]);
        $result = $this->publisher->publish([$this->path], self::BUCKET, '', $this->client($handler))[0];
        self::assertSame('error', $result['status']);
        self::assertSame('concurrent_write_retry', $result['reason']);
        self::assertCount(0, $handler);
    }

    private function checksum(): string
    {
        return base64_encode(hash('sha256', $this->bytes, true));
    }

    private function putError(int $status): AwsException
    {
        return new AwsException('S3 fixture response', new Command('PutObject'), ['response' => new Response($status)]);
    }

    private function requireSdk(): void
    {
        if (!class_exists(S3Client::class)) {
            self::markTestSkipped('An optional AWS SDK for PHP is required to exercise mocked S3 requests.');
        }
    }

    private function client(MockHandler $handler): S3Client
    {
        return new S3Client([
            'version' => '2006-03-01',
            'region' => 'us-east-1',
            'credentials' => ['key' => 'mock-access-key', 'secret' => 'mock-secret-key'],
            'retries' => 0,
            'handler' => $handler,
        ]);
    }
}
