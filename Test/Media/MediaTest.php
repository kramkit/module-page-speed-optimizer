<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Media;

use KramKit\PageSpeedOptimizer\Console\MediaCommand;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Media\Batch;
use KramKit\PageSpeedOptimizer\Model\Media\Cleanup;
use KramKit\PageSpeedOptimizer\Model\Media\ImageInfo;
use KramKit\PageSpeedOptimizer\Model\Media\Index;
use KramKit\PageSpeedOptimizer\Model\Media\Interest;
use KramKit\PageSpeedOptimizer\Model\Media\Library;
use KramKit\PageSpeedOptimizer\Model\Media\Paths;
use KramKit\PageSpeedOptimizer\Model\Media\Processor;
use KramKit\PageSpeedOptimizer\Model\Media\Settings;
use KramKit\PageSpeedOptimizer\Model\Media\Variants;
use KramKit\PageSpeedOptimizer\Observer\Media\ProductImages;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class MediaTest extends TestCase
{
    private string $root;
    private string $media;
    private Batch $batch;
    private Variants $variants;
    private Interest $interest;
    private Cleanup $cleanup;
    private Library $library;
    private Paths $paths;
    private Index $index;
    private Settings $settings;
    private Config $config;
    private StoreManagerInterface $stores;
    private array $options;

    protected function setUp(): void
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            self::markTestSkipped('Media tests require GD with WebP.');
        }
        $this->root = sys_get_temp_dir() . '/media-test-' . bin2hex(random_bytes(6));
        $this->media = $this->root . '/pub/media';
        mkdir($this->media . '/catalog/product/cache', 0755, true);
        mkdir($this->media . '/catalog/category', 0755, true);
        mkdir($this->media . '/wysiwyg', 0755, true);
        mkdir($this->media . '/private', 0755, true);
        mkdir($this->root . '/var');

        $this->options = [
            1 => [
                'media/widths' => '64,100,480,100,2048', 'media/quality' => '82', 'media/limit' => '20',
                'media/formats' => 'avif,webp,original',
                'media/folders' => 'catalog/product,catalog/category,wysiwyg,private,../elsewhere',
            ],
            2 => [
                'media/widths' => '120', 'media/quality' => '75', 'media/limit' => '20',
                'media/formats' => 'original', 'media/folders' => 'wysiwyg',
            ],
        ];
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(
            fn (string $path, string $scopeType, int $id) => $this->options[$id][substr($path, 14)] ?? ''
        );
        $this->config = new Config($scope);
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            fn (string $type, ?bool $secure = null): string => ($secure === false ? 'http' : 'https')
                . '://shop.example/shop/media/'
        );
        $store->method('getId')->willReturn(1);
        $store->method('getIsActive')->willReturn(true);
        $this->stores = $this->createStub(StoreManagerInterface::class);
        $this->stores->method('getStore')->willReturn($store);
        $this->stores->method('getDefaultStoreView')->willReturn($store);
        $this->stores->method('getStores')->willReturn([1 => $store]);
        $paths = $this->paths = new Paths(new DirectoryList($this->root));
        $settings = $this->settings = new Settings($this->config);
        $index = $this->index = new Index($paths);
        $this->variants = new Variants($paths, $settings, $index, $this->stores);
        $this->interest = new Interest($this->config, $this->variants, $paths);
        $this->cleanup = new Cleanup($paths, $index, $settings, $this->stores);
        $this->library = new Library($paths, $index, $settings, $this->variants);
        $this->batch = new Batch(
            $paths,
            $settings,
            $index,
            new Processor($paths, $index, new ImageInfo()),
            $this->interest,
            new NullLogger()
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $item) {
            $item->isLink() || !$item->isDir() ? unlink($item->getPathname()) : rmdir($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testDryRunAndResumptionWithImmutableResponsiveFiles(): void
    {
        $paths = ['catalog/product/cache/商品 café.png', 'catalog/category/banner.png', 'wysiwyg/photo.png'];
        foreach ($paths as $path) {
            $this->fixturePng($path);
            $original[$path] = hash_file('sha256', $this->media . '/' . $path);
            self::assertSame([], $this->variants->lookup($this->url($path), 1));
        }

        $dryRun = $this->batch->run(1, 1, true);
        self::assertSame(1, $dryRun['dry_run']);
        self::assertSame(1, $dryRun['converted']);
        self::assertGreaterThan(0, $dryRun['generated']);
        self::assertDirectoryDoesNotExist($this->media . '/' . Paths::OUTPUT);
        self::assertSame(0, $this->batch->status(1)['processed']);

        $started = $this->batch->run(1, 1);
        self::assertSame(1, $started['processed']);
        self::assertSame(0, $started['complete']);
        self::assertSame($started, $this->batch->status(1));
        $this->batch->run(1, 1);
        $this->batch->run(1, 1);
        $last = $this->batch->run(1, 1);
        self::assertSame(1, $last['complete']);

        $variantFiles = [];
        foreach ($paths as $path) {
            $entry = $this->variants->lookup($this->url($path), 1);
            self::assertSame(240, $entry['width']);
            self::assertSame(120, $entry['height']);
            self::assertArrayHasKey('fallback', $entry);
            self::assertArrayHasKey('image/webp', $entry['sources']);
            if (function_exists('imageavif')) {
                self::assertArrayHasKey('image/avif', $entry['sources']);
            }
            foreach ($entry['sources'] as $srcset) {
                preg_match_all('~(https://[^ ,]+) (\d+)w~', $srcset, $matches);
                self::assertSame(['64', '100', '240'], $matches[2]);
                foreach ($matches[1] as $i => $url) {
                    $variantFile = $this->assetPath($url);
                    $variantFiles[$variantFile] = fileinode($variantFile);
                    $size = getimagesize($variantFile);
                    self::assertSame((int) $matches[2][$i], $size[0]);
                    self::assertLessThan(filesize($this->media . '/' . $path), filesize($variantFile));
                }
            }
            $fallback = $this->assetPath($entry['fallback']);
            self::assertSame(IMAGETYPE_PNG, getimagesize($fallback)[2]);
            self::assertLessThan(filesize($this->media . '/' . $path), filesize($fallback));
            $pixel = imagecolorat(imagecreatefrompng($fallback), 0, 0);
            self::assertSame(127, ($pixel >> 24) & 127);
            $pathsForWebp = explode(', ', $entry['sources']['image/webp']);
            [$firstWebp] = explode(' ', $pathsForWebp[0]);
            $pixel = imagecolorat(imagecreatefromwebp($this->assetPath($firstWebp)), 0, 0);
            self::assertSame(127, ($pixel >> 24) & 127);
            self::assertSame($original[$path], hash_file('sha256', $this->media . '/' . $path));
        }

        $repeat = $this->batch->run(1, 10);
        self::assertSame(3, $repeat['unchanged']);
        self::assertSame(0, $repeat['generated']);
        foreach ($variantFiles as $variant => $inode) {
            self::assertSame($inode, fileinode($variant));
        }

        $path = $paths[0];
        $relative = $this->variants->lookup($this->url($path, true), 1);
        self::assertStringStartsWith('/shop/media/' . Paths::OUTPUT . '/', $relative['fallback']);
        self::assertSame([], $this->variants->lookup($this->url($path), 2));
        self::assertSame([], $this->variants->lookup($this->url($path) . '?transform=1', 1));
        self::assertSame([], $this->variants->lookup(str_replace('shop.example', 'different.example', $this->url($path)), 1));
        self::assertSame([], $this->variants->lookup(str_replace('/cache/', '/cache%2F', $this->url($path)), 1));

        $this->fixturePng($path, 200);
        self::assertSame([], $this->variants->lookup($this->url($path), 1));
        self::assertSame(1, $this->batch->run(1, 10)['converted']);
        self::assertSame(200, $this->variants->lookup($this->url($path), 1)['width']);
    }

    public function testSkipAnimationUnsafePathsAndOversizedInputs(): void
    {
        $this->fixturePng('private/secret.png');
        symlink($this->media . '/private', $this->media . '/wysiwyg/linked');
        symlink($this->media . '/private/secret.png', $this->media . '/wysiwyg/symlink.png');
        $this->fixturePng('wysiwyg/animated.png');
        $target = $this->media . '/wysiwyg/animated.png';
        $original = file_get_contents($target);
        $chunk = 'acTL' . pack('NN', 2, 0);
        file_put_contents($target, substr($original, 0, 33) . pack('N', 8) . $chunk . pack('N', crc32($chunk))
            . substr($original, 33));

        $gif = imagecreate(30, 20);
        imagecolorallocate($gif, 200, 190, 100);
        imagegif($gif, $this->media . '/wysiwyg/static.gif');
        $static = file_get_contents($this->media . '/wysiwyg/static.gif');
        $table = (ord($static[10]) & 0x80) === 0 ? 0 : 3 * (2 << (ord($static[10]) & 7));
        $frame = substr($static, 13 + $table, -1);
        file_put_contents($this->media . '/wysiwyg/animated.gif', substr($static, 0, -1) . $frame . "\x3b");

        $jpg = imagecreatetruecolor(300, 240);
        imagefill($jpg, 0, 0, imagecolorallocate($jpg, 200, 10, 10));
        imagejpeg($jpg, $this->media . '/wysiwyg/oriented.jpg');
        $jpg = file_get_contents($this->media . '/wysiwyg/oriented.jpg');
        $exif = "Exif\0\0II" . pack('vVvvvVv', 42, 8, 1, 0x0112, 3, 1, 6) . "\0\0" . pack('V', 0);
        file_put_contents($this->media . '/wysiwyg/oriented.jpg',
            substr($jpg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpg, 2));
        $large = fopen($this->media . '/wysiwyg/oversize.png', 'wb');
        fwrite($large, $original);
        ftruncate($large, ImageInfo::MAX_BYTES + 1);
        fclose($large);
        file_put_contents($this->media . '/wysiwyg/wrong-format.jpg', $original);

        $probe = new ImageInfo();
        self::assertSame('gif', $probe->inspect($static, 'gif')['format']);
        self::assertNull($probe->inspect(file_get_contents($this->media . '/wysiwyg/animated.gif'), 'gif'));
        self::assertNull($probe->inspect(file_get_contents($target), 'png'));
        self::assertNull($probe->inspect(file_get_contents($this->media . '/wysiwyg/oriented.jpg'), 'jpg'));
        $stats = $this->batch->run(1, 20);
        self::assertSame(0, $stats['errors'], json_encode($stats));
        self::assertSame(6, $stats['processed']);
        foreach (['private/secret.png', 'wysiwyg/linked/secret.png', 'wysiwyg/symlink.png', 'wysiwyg/animated.png',
            'wysiwyg/animated.gif', 'wysiwyg/oriented.jpg', 'wysiwyg/oversize.png', 'wysiwyg/wrong-format.jpg'] as $path
        ) {
            self::assertSame([], $this->variants->lookup($this->url($path), 1), $path);
        }
    }

    public function testCliLockAndMissingVariantRecovery(): void
    {
        $path = 'wysiwyg/banner.png';
        $this->fixturePng($path);
        $tester = new CommandTester(new MediaCommand($this->batch, $this->cleanup, $this->config, $this->stores));
        self::assertSame(2, $tester->execute(['--limit' => '0']));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('Dry run', $tester->getDisplay());
        $lock = fopen($this->root . '/var/kramkit-pagespeed/media/batch.lock', 'c+b');
        try {
            flock($lock, LOCK_EX);
            self::assertSame(1, $tester->execute([]));
            self::assertStringContainsString('writer lock', $tester->getDisplay());
        } finally {
            fclose($lock);
        }
        self::assertSame(0, $tester->execute([]));
        $entry = $this->variants->lookup($this->url($path), 1);
        unlink($this->assetPath($entry['fallback']));
        self::assertArrayNotHasKey('fallback', $this->variants->lookup($this->url($path), 1));

        self::assertSame(1, $this->batch->run(1, 20)['generated']);
        self::assertSame($entry, $this->variants->lookup($this->url($path), 1));
        self::assertSame(0, $tester->execute(['--status' => true]));
        self::assertStringContainsString('Finished at', $tester->getDisplay());
        self::assertSame(0, $tester->execute(['--cleanup' => true, '--dry-run' => true]));
        self::assertStringContainsString('Eligible bytes', $tester->getDisplay());
    }

    public function testSameFormatAlternativesForJpegAndStaticGif(): void
    {
        $this->options[1]['media/formats'] = 'original';
        $jpeg = imagecreatetruecolor(300, 240);
        imagefill($jpeg, 0, 0, imagecolorallocate($jpeg, 150, 30, 50));
        $jpegPath = $this->media . '/wysiwyg/banner.jpeg';
        imagejpeg($jpeg, $jpegPath, 100);
        $jpegBytes = file_get_contents($jpegPath);
        file_put_contents($jpegPath, substr($jpegBytes, 0, 2) . "\xff\xfe" . pack('n', 8194)
            . str_repeat('x', 8192) . substr($jpegBytes, 2));

        $gif = imagecreate(30, 20);
        imagecolorallocate($gif, 200, 190, 100);
        $gifPath = $this->media . '/wysiwyg/banner.gif';
        imagegif($gif, $gifPath);
        $gifBytes = file_get_contents($gifPath);
        $comment = "\x21\xfe" . str_repeat("\xff" . str_repeat('x', 255), 32) . "\0";
        file_put_contents($gifPath, substr($gifBytes, 0, -1) . $comment . "\x3b");

        $stats = $this->batch->run(1, 20);
        self::assertSame(2, $stats['generated']);
        self::assertSame(2, $stats['converted']);
        self::assertSame(0, $stats['errors']);
        $jpegEntry = $this->variants->lookup($this->url('wysiwyg/banner.jpeg'), 1);
        $gifEntry = $this->variants->lookup($this->url('wysiwyg/banner.gif'), 1);
        self::assertSame([], $jpegEntry['sources']);
        self::assertSame([], $gifEntry['sources']);
        self::assertSame([300, 240, IMAGETYPE_JPEG], array_slice(getimagesize($this->assetPath($jpegEntry['fallback'])), 0, 3));
        self::assertSame([30, 20, IMAGETYPE_GIF], array_slice(getimagesize($this->assetPath($gifEntry['fallback'])), 0, 3));
    }

    public function testViewedMediaPriorityPreservesNormalScanAndExpires(): void
    {
        $viewed = 'wysiwyg/viewed café.png';
        $normal = 'catalog/category/normal.png';
        $later = 'catalog/product/cache/later.png';
        $expired = 'wysiwyg/expired.png';
        $private = 'private/secret.png';
        foreach ([$viewed, $normal, $later, $expired, $private] as $path) {
            $this->fixturePng($path);
        }
        symlink($this->media . '/' . $private, $this->media . '/wysiwyg/link.png');
        $state = $this->root . '/var/kramkit-pagespeed/media/viewed';
        $url = $this->url($viewed);
        $action = 'catalog_product_view';

        $this->interest->record(1, $action, [$url]);
        self::assertDirectoryDoesNotExist($state);
        $this->options[1]['media/viewed'] = '1';
        $this->options[2]['media/viewed'] = '1';
        $this->interest->record(1, 'checkout_index_index', [$url]);
        self::assertDirectoryDoesNotExist($state);

        $this->interest->record(1, $action, [
            $url,
            $this->url($viewed, true),
            $this->url($private),
            $this->url('wysiwyg/link.png'),
            $url . '?ref=private',
            $url . '#private',
            str_replace('shop.example', 'outside.example', $url),
            $this->url('wysiwyg/nonexistent.png'),
            'https://shop.example/shop/media/wysiwyg/%2e%2e/private/secret.png',
            'https://shop.example/shop/media/wysiwyg%2Fviewed%20caf%C3%A9.png',
            '/outside/media/wysiwyg/viewed%20caf%C3%A9.png',
            '',
            $this->url($later),
        ]);
        $cache = $state . '/store-1/product.json';
        $record = json_decode(file_get_contents($cache), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame([$viewed], array_keys($record));
        self::assertSame([], $this->interest->sample(2, false));
        $this->interest->record(2, $action, [$this->url($normal), $this->url($expired)]);
        self::assertSame([$expired], $this->interest->sample(2, false));
        self::assertSame([$viewed], $this->interest->sample(1, false));

        $record[$expired] = time() - 86401;
        $record[$viewed] = time() - 86400 + 45;
        $stored = json_encode($record, JSON_THROW_ON_ERROR);
        file_put_contents($cache, $stored);
        $single = $this->batch->run(1, 1, true);
        self::assertSame(0, $single['prioritized']);
        self::assertSame(1, $single['processed']);
        $dryRun = $this->batch->run(1, 20, true);
        self::assertSame(1, $dryRun['prioritized']);
        self::assertSame(4, $dryRun['processed']);
        self::assertSame($stored, file_get_contents($cache));
        self::assertDirectoryDoesNotExist($this->media . '/' . Paths::OUTPUT);

        $stats = $this->batch->run(1, 2);
        self::assertSame(2, $stats['processed']);
        self::assertSame(1, $stats['prioritized']);
        self::assertNotSame([], $this->variants->lookup($url, 1));
        self::assertNotSame([], $this->variants->lookup($this->url($normal), 1));
        self::assertSame([], $this->variants->lookup($this->url($later), 1));
        self::assertSame([$viewed => $record[$viewed]], json_decode(file_get_contents($cache), true));

        $this->options[1]['media/viewed'] = '0';
        self::assertSame([], $this->interest->sample(1, false));
        $next = $this->batch->run(1, 2);
        self::assertSame(0, $next['prioritized']);
        self::assertNotSame([], $this->variants->lookup($this->url($later), 1));
    }

    public function testLibraryUsesRealFileSizesAndFindsDuplicates(): void
    {
        $this->options[1]['media/best_format'] = '1';
        $original = 'wysiwyg/market café.png';
        $copy = 'catalog/category/copy.png';
        $this->fixturePng($original);
        self::assertTrue(copy($this->media . '/' . $original, $this->media . '/' . $copy));
        self::assertSame(2, $this->batch->run(1, 20)['converted']);
        $before = $this->variants->lookup($this->url($original), 1);
        $this->options[1]['media/blur'] = '1';
        self::assertSame($before, $this->variants->lookup($this->url($original), 1));
        self::assertSame(2, $this->batch->run(1, 20)['generated']);
        $rows = array_column($this->library->page(1)['rows'], null, 'path');
        self::assertSame([$copy], $rows[$original]['duplicates']);
        self::assertSame([$original], $rows[$copy]['duplicates']);
        $variants = $this->variants->lookup($this->url($original), 1);
        self::assertSame($before['sources'], $variants['sources']);
        $placeholder = $this->assetPath($variants['placeholder']);
        self::assertSame([24, 12, IMAGETYPE_PNG], array_slice(getimagesize($placeholder), 0, 3));
        self::assertLessThan(4097, filesize($placeholder));
        self::assertSame(127, (imagecolorat(imagecreatefrompng($placeholder), 0, 0) >> 24) & 127);
        $sizes = [];
        foreach ($rows[$original]['formats'] as $type => $format) {
            $size = filesize($this->assetPath($format['url']));
            self::assertSame($size, $format['bytes']);
            self::assertSame(filesize($this->media . '/' . $original) - $size, $format['saved']);
            if ($type !== 'original') {
                $sizes[$type] = $size;
            }
        }
        asort($sizes);
        self::assertSame(array_key_first($sizes), $variants['preferred']);
        self::assertSame([], $this->library->page(2)['rows']);
        $this->fixturePng($copy, 200);
        $rows = array_column($this->library->page(1)['rows'], null, 'path');
        self::assertSame([], $rows[$original]['duplicates']);
        self::assertArrayNotHasKey($copy, $rows);
    }

    public function testCleanupWaitsForGraceAndPreservesCurrentVariants(): void
    {
        $old = 'wysiwyg/replace.png';
        $other = 'catalog/category/keep.png';
        $this->fixturePng($old);
        $this->fixturePng($other);
        $this->batch->run(1, 20);
        $profile = $this->settings->forStore(1)['id'];
        $oldKey = $this->index->read($old, $profile)['asset'];
        $oldFile = $this->assetPath($this->variants->lookup($this->url($old), 1)['fallback']);
        $otherFile = $this->assetPath($this->variants->lookup($this->url($other), 1)['fallback']);
        self::assertNotSame($oldFile, $otherFile);
        $this->fixturePng($old, 200);
        $this->batch->run(1, 20);
        $newFile = $this->assetPath($this->variants->lookup($this->url($old), 1)['fallback']);
        $folder = $this->paths->stateDirectory('assets/' . substr($oldKey, 0, 2));
        $meta = $oldKey . '.json';
        self::assertSame(1, $this->cleanup->run(100, true)['stale']);
        self::assertSame(0, $this->paths->readJson($folder, $meta)['stale_at']);
        self::assertSame(0, $this->cleanup->run(100, false)['deleted']);
        $record = $this->paths->readJson($folder, $meta);
        self::assertGreaterThan(0, $record['stale_at']);
        $record['stale_at'] = time() - 8 * 86400;
        $record['files'][] = substr($otherFile, strlen($this->media) + 1);
        self::assertTrue($this->index->assetRecord($oldKey, $record));
        $preview = $this->cleanup->run(100, true);
        self::assertGreaterThan(0, $preview['eligible']);
        self::assertGreaterThan(0, $preview['eligible_bytes']);
        self::assertSame(0, $preview['deleted']);
        self::assertFileExists($oldFile);
        $lock = $this->paths->openWriterLock($this->paths->stateDirectory(''));
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            self::assertSame(1, $this->cleanup->run(100, false)['locked']);
        } finally {
            fclose($lock);
        }
        self::assertSame($preview['eligible'], $this->cleanup->run(100, false)['deleted']);
        self::assertFileDoesNotExist($oldFile);
        self::assertFileExists($otherFile);
        self::assertFileExists($newFile);
        self::assertFileExists($this->media . '/' . $old);
    }

    public function testFinalizedProductUploadsCanBePrioritizedIndependently(): void
    {
        $path = 'catalog/product/upload.png';
        $this->fixturePng($path);
        $this->fixturePng('catalog/category/normal.png');
        $this->interest->recordUpload(1, [$path]);
        self::assertSame([], $this->interest->sample(1, false));
        $this->options[1]['media/optimize_uploads'] = '1';
        $product = $this->createStub(Product::class);
        $product->method('getData')->willReturn(['images' => [
            ['file' => '/absent.png'], ['file' => '/upload.png'], ['file' => '/../../catalog/category/normal.png'],
        ]]);
        $product->method('getStoreIds')->willReturn([1]);
        $observer = new ProductImages($this->interest, $this->stores, new NullLogger());
        $observer->execute(new Observer(['event' => new Event(['product' => $product])]));
        self::assertSame([$path], $this->interest->sample(1, false));
        self::assertSame([], $this->interest->sample(2, false));
        $stats = $this->batch->run(1, 2);
        self::assertSame(1, $stats['prioritized']);
        self::assertSame(2, $stats['processed']);
    }

    private function fixturePng(string $path, int $width = 240): void
    {
        $image = imagecreatetruecolor($width, 120);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 12, 12, $width - 13, 108, imagecolorallocatealpha($image, 90, 160, 200, 28));
        imagepng($image, $this->media . '/' . $path, 0);
    }

    private function url(string $path, bool $relative = false): string
    {
        return ($relative ? '' : 'https://shop.example') . '/shop/media/'
            . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function assetPath(string $url): string
    {
        return $this->media . '/' . substr($url, strlen('https://shop.example/shop/media/'));
    }
}
