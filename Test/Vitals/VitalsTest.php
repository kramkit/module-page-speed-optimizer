<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Vitals;

use KramKit\PageSpeedOptimizer\Controller\Beacon\Index;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Vitals\Metrics;
use KramKit\PageSpeedOptimizer\Model\Vitals\Report;
use KramKit\PageSpeedOptimizer\Model\Vitals\Storage;
use KramKit\PageSpeedOptimizer\Model\Vitals\Tag;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class VitalsTest extends TestCase
{
    private const FORM = [
        'consent' => '1', 'page' => 'product', 'device' => 'mobile', 'browser' => 'chrome',
        'form_key' => 'AbC123DeF456GhI7', 'lcp' => '2450', 'inp' => '205', 'cls' => '0',
        'fcp' => '1799', 'ttfb' => '801', 'lcp_element' => 'image'
    ];

    private Storage $storage;
    private Metrics $metrics;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/speed-vitals-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/var', 0700, true);
        $this->storage = new Storage(new DirectoryList($this->root));
        $this->metrics = new Metrics();
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testSchemaRejectsPrivateAndInvalidFields(): void
    {
        self::assertSame(['lcp' => 2500, 'inp' => 225, 'cls' => 0, 'fcp' => 1800, 'ttfb' => 900],
            $this->metrics->beacon(self::FORM)['buckets']);
        foreach ([
            ['consent' => '0'], ['url' => '/商品?email=private@example.test'], ['uid' => '17'],
            ['page' => 'checkout'], ['device' => ['mobile']], ['browser' => 'Chrome/100'],
            ['inp' => '-1'], ['cls' => '0.1'], ['fcp' => '120001'], ['lcp_element' => 'IMG']
        ] as $invalid) {
            self::assertNull($this->metrics->beacon(array_replace(self::FORM, $invalid)));
        }
        self::assertNull($this->metrics->beacon(array_diff_key(self::FORM, ['lcp' => true])));
    }

    public function testWeightedPercentilesFiltersAndTwoTypesOfAlert(): void
    {
        $now = strtotime('2026-03-19 12:00:00 UTC');
        $good = $this->metrics->beacon(self::FORM);
        $worse = $this->metrics->beacon(array_replace(self::FORM, ['lcp' => '3100', 'cls' => '125']));
        $desktop = $this->metrics->beacon(array_replace(self::FORM, [
            'device' => 'desktop', 'browser' => 'firefox', 'page' => 'category', 'lcp' => '1400'
        ]));
        for ($i = 0; $i < 25; $i++) {
            self::assertTrue($this->storage->record(1, $good, $now - 8 * 86400));
            self::assertTrue($this->storage->record(1, $worse, $now - 2 * 86400));
            self::assertTrue($this->storage->record(1, $desktop, $now - 2 * 86400));
        }
        self::assertTrue($this->storage->record(2, $desktop, $now - 2 * 86400));
        self::assertTrue($this->storage->record(1, $desktop, $now - 50 * 86400));

        $reports = new Report($this->metrics, $this->storage, $this->config());
        $report = $reports->build(1, ['days' => 7, 'page' => 'product', 'device' => 'mobile', 'browser' => 'chrome'], $now);
        self::assertSame(['p75' => 3500, 'count' => 25], $report['summary']['lcp']);
        self::assertSame(3500, $report['alerts']['lcp']['threshold']);
        self::assertEquals(40, $report['alerts']['lcp']['regression']['percent']);
        self::assertNull($report['alerts']['cls']['regression']['percent']);
        self::assertSame(['image' => 25], $report['slowest']['product']['elements']);
        self::assertCount(7, $report['trends']);
        self::assertSame(['product', 'category'], array_keys($reports->build(1, [], $now)['slowest']));
        self::assertSame(['p75' => 1500, 'count' => 1], $reports->build(2, [], $now)['summary']['lcp']);
        self::assertSame(['p75' => 1500, 'count' => 26],
            $reports->build(1, ['days' => 90, 'device' => 'desktop'], $now)['summary']['lcp']);
        self::assertSame(2500, $this->metrics->percentile([3500 => 2, 2500 => 98])['p75']);
        self::assertSame(['p75' => null, 'count' => 0], $reports->build(1, ['browser' => 'safari'], $now)['summary']['lcp']);
    }

    public function testStorageBoundsContentionAndPrunesExpiredFiles(): void
    {
        $now = strtotime('2026-03-19 12:00:00 UTC');
        $sample = $this->metrics->beacon(self::FORM);
        $dir = $this->root . '/var/kramkit-pagespeed/vitals/store-1';
        self::assertTrue($this->storage->record(1, $sample, $now - 90 * 86400));
        self::assertTrue($this->storage->record(1, $sample, $now - 89 * 86400));
        $old = $dir . '/2025-12-19-product.json';
        self::assertFileExists($old);
        $lock = fopen($dir . '/write.lock', 'r+');
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            self::assertFalse($this->storage->record(1, $sample, $now));
        } finally {
            fclose($lock);
        }
        for ($i = 0; $i < 240; $i++) {
            self::assertTrue($this->storage->record(1, $sample, $now));
        }
        self::assertFalse($this->storage->record(1, $sample, $now));
        self::assertTrue($this->storage->record(1, $sample, $now + 60));
        self::assertFileDoesNotExist($old);
        self::assertFileExists($dir . '/2025-12-20-product.json');
        $file = $dir . '/2026-03-19-product.json';
        self::assertSame(0600, fileperms($file) & 0777);
        self::assertSame(241, $this->storage->day(1, $now, 'product')['mobile']['chrome']['lcp'][2500]);
        self::assertStringNotContainsString(self::FORM['form_key'], file_get_contents($file));
        self::assertStringNotContainsString('consent', file_get_contents($file));
        $this->storage->prune($now + 91 * 86400);
        self::assertFileDoesNotExist($file);
    }

    public function testControllerRequiresProperOriginConsentAndFormKey(): void
    {
        $this->assertBeaconResponse(404, $this->config(false), self::FORM);
        $this->assertBeaconResponse(403, $this->config(), self::FORM, 'https://cross.example.test');
        $this->assertBeaconResponse(403, $this->config(), self::FORM, 'https://store.example.test:8443');
        $this->assertBeaconResponse(403, $this->config(), self::FORM, 'https://store.example.test', true, 'same-site');
        $this->assertBeaconResponse(400, $this->config(), self::FORM, 'https://store.example.test', false);
        $this->assertBeaconResponse(400, $this->config(), array_replace(self::FORM, ['consent' => '0']));
        $this->assertBeaconResponse(400, $this->config(), array_replace(self::FORM, ['url' => '/private']));
        self::assertFalse($this->storage->exists());
        $this->assertBeaconResponse(204, $this->config(), self::FORM, 'https://store.example.test:443');
        self::assertSame(1, $this->storage->day(1, time(), 'product')['mobile']['chrome']['lcp'][2500]);
    }

    public function testTagIsOptInAndUsesStoreScopeWithoutSessionParameters(): void
    {
        $assets = $this->createStub(Repository::class);
        $assets->method('getUrl')->willReturn('https://static.example.test/vitals.js');
        $url = $this->createMock(UrlInterface::class);
        $url->expects(self::once())->method('getUrl')->with('kkspeed_vitals/beacon/index', [
            '_scope' => 1, '_secure' => true, '_nosid' => true
        ])->willReturn('https://store.example.test/kkspeed-vitals/beacon/index/');
        $request = $this->createStub(Http::class);
        $request->method('isSecure')->willReturn(true);
        $escaper = $this->createStub(Escaper::class);
        $escaper->method('escapeUrl')->willReturnArgument(0);
        $escaper->method('escapeHtmlAttr')->willReturnArgument(0);
        self::assertSame('', (new Tag($this->config(false), $assets, $url, $request, $escaper))
            ->render(1, 'catalog_product_view'));
        $tag = new Tag($this->config(), $assets, $url, $request, $escaper);
        self::assertSame('', $tag->render(1, 'checkout_index_index'));
        self::assertStringContainsString('data-page="product"', $tag->render(1, 'catalog_product_view'));
    }

    private function config(bool $enabled = true): Config
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static fn(string $path) => match ($path) {
            'kramkit_speed/vitals/enabled' => $enabled ? '1' : '0',
            'kramkit_speed/general/mode' => 'live',
            'kramkit_speed/budget/regression' => '15',
            'kramkit_speed/pages/product' => '2',
            default => ''
        });
        return new Config($scope);
    }

    private function assertBeaconResponse(
        int $status,
        Config $config,
        array $form,
        string $origin = 'https://store.example.test',
        bool $validForm = true,
        string $site = 'same-origin'
    ): void {
        $request = $this->createStub(Http::class);
        $request->method('getHeader')->willReturnMap([
            ['Origin', false, $origin], ['Sec-Fetch-Site', false, $site],
            ['Content-Type', false, 'application/x-www-form-urlencoded']
        ]);
        $request->method('getScheme')->willReturn('https');
        $request->method('getHttpHost')->willReturn('store.example.test');
        $request->method('getPostValue')->willReturn($form);
        $request->method('getContent')->willReturn(http_build_query($form));
        $request->method('getParam')->willReturn($form['form_key']);
        $factory = $this->createStub(ResultFactory::class);
        $factory->method('create')->willReturn(new Raw());
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willReturn($validForm);
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $action = new Index($request, $factory, $validator, $stores, $config, $this->metrics, $this->storage);
        $response = $this->createMock(HttpInterface::class);
        $response->expects(self::once())->method('setHttpResponseCode')->with($status);
        $action->execute()->renderResult($response);
    }
}
