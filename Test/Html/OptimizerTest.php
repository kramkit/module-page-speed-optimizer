<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Html;

use KramKit\PageSpeedOptimizer\Model\Asset\Bundles;
use KramKit\PageSpeedOptimizer\Model\Asset\Manifest;
use KramKit\PageSpeedOptimizer\Model\Asset\Storage;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Config\Rules;
use KramKit\PageSpeedOptimizer\Model\Html\Images;
use KramKit\PageSpeedOptimizer\Model\Html\Optimizer;
use KramKit\PageSpeedOptimizer\Model\Html\Opportunities;
use KramKit\PageSpeedOptimizer\Model\Release\Profiles;
use KramKit\PageSpeedOptimizer\Model\Html\Resources;
use KramKit\PageSpeedOptimizer\Model\Html\Scanner;
use KramKit\PageSpeedOptimizer\Model\Media\Variants;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class OptimizerTest extends TestCase
{
    private Config $config;
    private Optimizer $optimizer;
    private array $options = [];

    protected function setUp(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 2) . '/etc/config.xml');
        foreach ($xml->default->kramkit_speed->children() as $group => $fields) {
            foreach ($fields->children() as $name => $value) {
                $this->options[$group . '/' . $name] = (string)$value;
            }
        }
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(fn($path) => $this->options[substr($path, 14)] ?? '');
        $this->config = new Config($scope);
        $scanner = new Scanner();
        $variants = $this->createStub(Variants::class);
        $variants->method('lookup')->willReturn([
            'width' => 960, 'height' => 600, 'fallback' => '/media/tiny.jpg',
            'sources' => ['image/avif' => '/media/a.avif 480w, /media/b.avif 960w', 'image/webp' => '/media/c.webp 960w']
        ]);
        $bundles = new Bundles(
            new Manifest(),
            new Storage(new DirectoryList(sys_get_temp_dir()), $this->createStub(StorageInterface::class)),
            $scanner,
            $this->createStub(StoreManagerInterface::class)
        );
        $this->optimizer = new Optimizer(
            $this->config, $scanner, new Images($variants), new Resources($this->config), $bundles
        );
    }

    private function render(string $body, string $head = ''): array
    {
        return $this->optimizer->run('<!doctype html><html><head>' . $head . '</head><body>' . $body
            . '</body></html>', 'cms_index_index', 1, '/static/delivery.js');
    }

    public function testSafeScopeAndSettings(): void
    {
        foreach ($this->options as $key => $value) {
            self::assertTrue(Rules::valid($key, $value), $key);
        }
        self::assertSame('off', $this->config->value('general/mode', 1));
        foreach (['checkout_index_index', 'customer_account_index', 'custom_order_page', 'checkout_cart_index'] as $action) {
            self::assertFalse($this->config->eligible($action, 1, '/'));
        }
        $this->options['pages/exclude'] = "/outlet/\n/限定";
        self::assertFalse($this->config->eligible('cms_page_view', 1, '/outlet/sale?test'));
        self::assertFalse($this->config->eligible('cms_page_view', 1, '/%E9%99%90%E5%AE%9A'));
        self::assertTrue($this->config->eligible('cms_page_view', 1, '/sale'));
        $this->options['pages/cms'] = '-1';
        self::assertFalse($this->config->eligible('cms_page_view', 1, '/sale'));
        foreach ([
            'assets/preload' => 'font javascript:bad', 'assets/preconnect' => 'https://host/path',
            'pages/home' => '21', 'assets/footer' => '/ads.js" onload=bad', 'media/widths' => '0,123',
            'media/folders' => 'catalog/product/../../private', 'media/formats' => 'pdf', 'budget/cls' => '-1'
        ] as $key => $value) {
            self::assertFalse(Rules::valid($key, $value), $key);
        }
    }

    public function testAdaptiveSkipsEmptyPagesAndHonorsIndependentRules(): void
    {
        $this->options = (new Profiles())->select('adaptive', []) + $this->options;
        $body = '<div>    <div>Store</div>    </div><IMG src="/logo.svg">'
            . '<img src="/placeholder/a.jpg"><img :src="actual"><iframe :src="clip"></iframe>'
            . '<template><img src="/fake.jpg"><video></video></template>';
        $print = '<link media="print" rel="stylesheet" href="/print.css">';
        $pass = $this->render($body, $print);
        self::assertSame(Opportunities::PASS, $pass['stats']['adaptive']);
        self::assertSame(1, $pass['stats']['bypassed']);
        self::assertSame($pass['stats']['before'], $pass['stats']['after']);
        self::assertStringContainsString($print . '</head><body>' . $body, $pass['html']);
        self::assertArrayHasKey('processing_us', $pass['stats']);

        $this->options['assets/defer'] = '/extra.js';
        $this->options['assets/preconnect'] = 'https://cdn.example';
        $this->options['general/restore'] = '1';
        $pass = $this->render($body, $print . '<script src="/extra.js"></script>');
        self::assertSame(1, $pass['stats']['defer']);
        self::assertSame(1, $pass['stats']['hints']);
        self::assertSame(1, $pass['stats']['runtime']);
        self::assertSame(0, $pass['stats']['print']);
        self::assertSame(0, $pass['stats']['compact']);
    }

    public function testAdaptiveSelectsOnlyTheRequiredWorkOnEachPage(): void
    {
        $this->options = (new Profiles())->select('adaptive', []) + $this->options;
        $head = '<link media="print" rel="stylesheet" href="/print.css">';
        $frame = $this->render('<iframe src="https://video.example/embed"></iframe>', $head);
        self::assertSame(Opportunities::SAFE, $frame['stats']['adaptive']);
        self::assertSame(1, $frame['stats']['frames']);
        $image = $this->render('<div>   <div><IMG alt="A > B" src="/café.jpg"></div></div>', $head);
        self::assertSame(Opportunities::BALANCED, $image['stats']['adaptive']);
        self::assertSame(1, $image['stats']['pictures']);
        self::assertSame(2, $image['stats']['compact']);
        self::assertSame(0, $image['stats']['print']);
        $video = $this->render('<video></video><video preload="none"></video>', $head);
        self::assertSame(Opportunities::AGGRESSIVE, $video['stats']['adaptive']);
        self::assertSame(1, $video['stats']['video']);
        self::assertSame(1, $video['stats']['print']);
        $this->options['assets/print'] = '0';
        self::assertSame(0, $this->render('<video></video>', $head)['stats']['print']);
        self::assertSame(Opportunities::PASS, $this->render('<video autoplay></video>', $head)['stats']['adaptive']);
    }

    public function testSafeKeepsNativeHintsAndDoesNotMissLateEligibleMarkup(): void
    {
        $this->options = (new Profiles())->select('safe', []) + $this->options;
        $this->options['pages/home'] = '0';
        $pass = $this->render(str_repeat('<img src="/placeholder/x">', 70) . '<IMG src="/late.jpg">');
        self::assertSame(1, $pass['stats']['lazy']);
        self::assertSame(1, $pass['stats']['decoding']);
        self::assertArrayNotHasKey('adaptive', $pass['stats']);
        self::assertSame(1, $this->render('<img src="/logo.svg">')['stats']['bypassed']);
        $this->options['assets/print'] = '1';
        self::assertSame(1, $this->render('', '<link rel="stylesheet" media="pr&#105;nt" href="/a.css">')['stats']['print']);
    }

    public function testOpaqueAndMerchantMarkupIsPreserved(): void
    {
        $protected = <<<'HTML'
<!-- <img src="/fake.jpg"> -->
<script nonce="abc">window.demo = '<img src="/fake.jpg">';</script>
<style>.button::after { content: '<img src="/x.jpg">'; }</style>
<pre>    <code>  <img src="/example.jpg"> </code>   </pre>
<textarea><img src="/x.jpg"></textarea>
<template><template><img src="/x.jpg"></template><img src="/z.jpg"></template>
<svg><title>Menu</title><path d="M1 1L4 4"/></svg>
<noscript><img src="/x.jpg"></noscript>
<img data-kk-skip src="/skip.jpg"><img src="/logo/brand.png"><img src="a" SRC="b">
<img :src="url" src="/dynamic.jpg"><img data-src="/actual.jpg" src="blank.png">
<span> Café </span>    <span>東京</span>
HTML;
        $pass = $this->render($protected);
        self::assertStringContainsString($protected, $pass['html']);
        self::assertSame(0, $pass['stats']['images']);
        $this->expectException(\UnexpectedValueException::class);
        $this->render('<div><img src="unclosed>');
    }

    public function testPreserveResponsiveSourcesAndRespectExplicitHints(): void
    {
        $this->options['media/enabled'] = '1';
        $this->options['media/viewed'] = '1';
        $pass = $this->render(<<<'HTML'
<img alt='quoted src="keep.jpg" >' src="/banner.jpg" sizes="80vw">
<picture><source srcset="/x.webp"><img src="/x.jpg" loading="eager"></picture>
<img src="/y.jpg" srcset="/sm.jpg 1x, /lg.jpg 2x">
<img src="/z.jpg" loading="eager" decoding="sync" srcset="/wide.jpg">
<iframe src="https://video.example/embed"></iframe><iframe srcdoc="&lt;p&gt;"></iframe>
HTML);
        self::assertSame(['/banner.jpg'], $pass['viewed']);
        self::assertSame(4, $pass['stats']['images']);
        self::assertSame(1, $pass['stats']['priority']);
        self::assertSame(1, $pass['stats']['pictures']);
        self::assertSame(1, $pass['stats']['lazy']);
        self::assertSame(1, $pass['stats']['frames']);
        self::assertStringContainsString('srcset="/media/a.avif 480w, /media/b.avif 960w" sizes="80vw"', $pass['html']);
        self::assertStringContainsString('width="960" height="600"', $pass['html']);
        self::assertStringContainsString('src="keep.jpg"', $pass['html']);
        self::assertStringContainsString('src="/media/tiny.jpg"', $pass['html']);
        self::assertStringContainsString('<img src="/x.jpg" loading="eager">', $pass['html']);
        self::assertStringContainsString('loading="lazy" decoding="async" src="/y.jpg" srcset="/sm.jpg 1x, /lg.jpg 2x"', $pass['html']);
        self::assertSame($pass['html'], $this->optimizer->run($pass['html'], 'cms_index_index', 1)['html']);
    }

    public function testDeliveryPlanInsertsHintsOnlyOnceAndKeepsDependencyOrder(): void
    {
        $this->options += [
            'assets/preload' => "image /hero.webp mobile\nfont /text.woff2\nimage /large.webp desktop",
            'assets/preconnect' => "https://cdn.example", 'assets/async' => '/helper.js',
            'assets/defer' => "/widget.js\n/require.js\n/payment.js", 'assets/footer' => '/newsletter.js'
        ];
        $this->options['assets/print'] = '1';
        $this->options['general/restore'] = '1';
        $this->options['loading/video'] = '1';
        $pass = $this->render("<div>\n   <div>Café</div></div><video></video><video autoplay></video>", <<<'HTML'
<title>Store</title>
<link rel="preload" href="/text.woff2" as="font">
<link rel="stylesheet" media="print" href="/print.css">
<script src="/require.js"></script><script src="/payment.js"></script>
<script src="/widget.js?cache=1"></script><script src="/helper.js"></script>
<script type="module" src="/helper.js"></script><script src="/newsletter.js"></script>
HTML);
        $html = $pass['html'];
        self::assertSame(3, $pass['stats']['hints']);
        self::assertSame(1, $pass['stats']['video']);
        self::assertSame(1, $pass['stats']['footer']);
        self::assertGreaterThan(0, $pass['stats']['compact']);
        self::assertStringContainsString('<script defer src="/widget.js?cache=1">', $html);
        self::assertStringContainsString('<script async src="/helper.js">', $html);
        self::assertStringContainsString('<script type="module" src="/helper.js">', $html);
        self::assertStringContainsString('<script src="/require.js"></script><script src="/payment.js"></script>', $html);
        self::assertStringContainsString('media="(max-width: 767px)"', $html);
        self::assertStringContainsString('media="(min-width: 768px)"', $html);
        self::assertLessThan(strpos($html, '/require.js'), strpos($html, '/hero.webp'));
        self::assertGreaterThan(strpos($html, '<body>'), strpos($html, '/print.css'));
        self::assertGreaterThan(strpos($html, '<body>'), strpos($html, '/newsletter.js'));
        self::assertSame(1, substr_count($html, 'data-kk-runtime'));
        $again = $this->optimizer->run($html, 'cms_index_index', 1, '/static/delivery.js');
        self::assertSame(0, $again['stats']['runtime']);
        self::assertSame(0, $again['stats']['hints']);
    }

    public function testTemporaryHeroSelectionProtectsTheCoverAndRestoresScope(): void
    {
        $this->options['pages/home'] = '1';
        $body = '<img src="/thumb.jpg" width="64"><img src="/promo.jpg">'
            . '<img src="/hero.jpg" data-kk-hero><img src="/banner.jpg" loading="lazy">';
        $pass = $this->config->preview(1, ['loading/smart_priority' => '1'], fn() => $this->render($body));
        self::assertStringContainsString('<img fetchpriority="high" src="/hero.jpg"', $pass['html']);
        self::assertSame(1, $pass['stats']['priority']);
        self::assertSame(1, $pass['stats']['lazy']);
        self::assertFalse($this->config->flag('loading/smart_priority', 1));
        self::assertStringContainsString('<img fetchpriority="high" src="/thumb.jpg"', $this->render($body)['html']);
    }

    public function testExplicitPriorityWinsOverTheAutomaticHero(): void
    {
        $this->options['loading/smart_priority'] = '1';
        $pass = $this->render('<img data-kk-hero src="/cover.jpg"><img fetchpriority="high" src="/main.jpg">');
        self::assertSame(0, $pass['stats']['priority']);
        self::assertSame(1, substr_count($pass['html'], 'fetchpriority="high"'));
    }

    public function testInteractionRequiresRuntimeAndRespectsProtectedServices(): void
    {
        $this->options['loading/embeds'] = '1';
        $this->options['assets/delay'] = "/widget.js\n/analytics.js\n/payment.js\n/consent.js";
        $head = '<script src="/widget.js" integrity="abc"></script><script src="/analytics.js"></script>'
            . '<script src="/payment.js"></script><script src="/consent.js"></script>';
        $body = '<iframe src="https://www.youtube-nocookie.com/embed/abc"></iframe>'
            . '<iframe src="https://player.vimeo.com/video/123"></iframe>'
            . '<iframe src="https://www.google.com/maps/embed?x=1"></iframe>'
            . '<iframe src="https://www.youtube.com.example.org/embed/abc"></iframe>';
        $pass = $this->render($body, $head);
        self::assertSame(1, $pass['stats']['delayed']);
        self::assertSame(3, $pass['stats']['embeds']);
        self::assertSame(4, $pass['stats']['blocking']);
        self::assertStringContainsString('<template data-kk-delay><script src="/widget.js"', $pass['html']);
        self::assertStringContainsString('data-embeds="1" data-delay="1"', $pass['html']);
        $offline = $this->optimizer->run('<html><head>' . $head . '</head><body>' . $body . '</body></html>', 'cms_index_index', 1);
        self::assertSame(0, $offline['stats']['delayed']);
        self::assertSame(0, $offline['stats']['embeds']);
    }
}
