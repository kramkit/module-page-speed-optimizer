<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Html;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Plugin\CriticalStyles;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Asset\File;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Theme\Block\Html\Header\CriticalCss;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CriticalStylesTest extends TestCase
{
    public function testNativeCriticalBlockRespectsPolicyAndRejectsUnsafeOrOversizedCss(): void
    {
        $config = $this->createStub(Config::class);
        $config->method('value')->willReturnOnConsecutiveCalls('preview', 'live', 'live', 'live', 'live', 'live');
        $config->method('flag')->willReturn(true);
        $config->method('eligible')->willReturn(true);
        $request = $this->createStub(Http::class);
        $request->method('getFullActionName')->willReturn('catalog_product_view');
        $request->method('getOriginalPathInfo')->willReturn('/product.html');
        $request->method('isGet')->willReturn(true);
        $request->method('isAjax')->willReturn(false);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $assets = $this->createMock(Repository::class);
        $file = $this->createStub(File::class);
        $path = sys_get_temp_dir() . '/' . bin2hex(random_bytes(6)) . '.css';
        $file->method('getSourceFile')->willReturn($path);
        $assets->expects(self::exactly(5))->method('createAsset')->with('css/kramkit/product.css')->willReturn($file);
        $plugin = new CriticalStyles($config, $request, $stores, $assets, new NullLogger());
        $native = $this->createStub(CriticalCss::class);
        try {
            file_put_contents($path, '.hero{height:40vh}');
            self::assertSame('base', $plugin->afterGetCriticalCssData($native, 'base'));
            self::assertSame("base\n.hero{height:40vh}", $plugin->afterGetCriticalCssData($native, 'base'));
            foreach (['</style>', '@import "evil.css"', 'a{background:url(img.jpg)}', str_repeat('x', 16385)] as $css) {
                file_put_contents($path, $css);
                clearstatcache(true, $path);
                self::assertSame('base', $plugin->afterGetCriticalCssData($native, 'base'));
            }
        } finally {
            unlink($path);
        }
    }
}
