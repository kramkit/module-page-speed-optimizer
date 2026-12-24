<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Asset;

use KramKit\PageSpeedOptimizer\Console\BuildCommand;
use KramKit\PageSpeedOptimizer\Model\Asset\Builder;
use KramKit\PageSpeedOptimizer\Model\Asset\Bundles;
use KramKit\PageSpeedOptimizer\Model\Asset\FontDisplay;
use KramKit\PageSpeedOptimizer\Model\Asset\Manifest;
use KramKit\PageSpeedOptimizer\Model\Asset\Storage;
use KramKit\PageSpeedOptimizer\Model\Html\Scanner;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\View\Deployment\Version\StorageInterface;
use Magento\Framework\Code\Minifier\Adapter\Css\CSSmin;
use Magento\Framework\Code\Minifier\Adapter\Js\JShrink;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use tubalmartin\CssMin\Minifier;

final class BundleTest extends TestCase
{
    private const PREFIX = 'frontend/Example/theme/en_US/assets/';
    private const BASE = 'https://assets.example.test/shop/static/version42/';
    private const ACTION = 'catalog_product_view';

    private string $root;
    private string $version = '42';
    private Builder $builder;
    private Storage $storage;
    private Bundles $bundles;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/speed-assets-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/var', 0755, true);
        mkdir($this->root . '/pub/static/' . self::PREFIX, 0755, true);

        $versionStorage = $this->createStub(StorageInterface::class);
        $versionStorage->method('load')->willReturnCallback(fn () => $this->version);
        $this->storage = new Storage(new DirectoryList($this->root), $versionStorage);
        $manifest = new Manifest();
        $store = $this->createStub(Store::class);
        $store->method('getBaseUrl')->willReturn(self::BASE);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $this->builder = new Builder(
            $manifest,
            $this->storage,
            new FontDisplay(),
            new CSSmin(new Minifier()),
            new JShrink()
        );
        $this->bundles = new Bundles($manifest, $this->storage, new Scanner(), $stores);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->root);
    }

    public function testCommandBuildsDeterministicAssetsAndRewritesExactTags(): void
    {
        $this->fixture('base.css', '/* A */ .salut { background: url(../img/ribbon.svg); }');
        $this->fixture('extra.css', '.café { color: red; }');
        $this->fixture('a.js', 'window.demo = []; // keep the next file on its own line');
        $this->fixture('b.js', 'window.demo.push("café");');
        $path = $this->plan([
            $this->definition('css', ['base.css', 'extra.css']),
            $this->definition('js', ['a.js', 'b.js'], false)
        ]);

        $command = new CommandTester(new BuildCommand($this->builder));
        self::assertSame(0, $command->execute(['--manifest' => $path]));
        self::assertStringContainsString('2 bundle definitions', $command->getDisplay());
        $plan = $this->builtManifest();
        self::assertSame(2, $this->builder->build($path));
        self::assertSame($plan, $this->builtManifest());
        [$style, $script] = json_decode($plan, true)['routes'][0]['bundles'];
        $css = file_get_contents($this->root . '/pub/static/' . $style['output']);
        self::assertStringContainsString('url(../img/ribbon.svg)', $css);
        self::assertStringContainsString('.café{color:red}', $css);
        self::assertStringNotContainsString('/* A */', $css);
        $js = file_get_contents($this->root . '/pub/static/' . $script['output']);
        self::assertStringContainsString("line\n;\nwindow.demo.push", $js);
        self::assertStringContainsString('café', $js);

        $html = $this->html(
            $this->style('base.css') . "\r\n" . $this->style('extra.css') . "\n"
            . $this->script('a.js', ' defer') . "\n" . $this->script('b.js', ' defer')
            . '<title>Panier</title>',
            $this->script('a.js') . $this->script('b.js')
        );
        self::assertSame(
            $this->html(
                '<link href="' . self::BASE . $style['output'] . '" media="all" rel="stylesheet">' . "\n"
                . '<script src="' . self::BASE . $script['output'] . '" defer></script><title>Panier</title>',
                $this->script('a.js') . $this->script('b.js')
            ),
            $this->bundles->rewrite($html, self::ACTION, 1)
        );
        self::assertSame($html, $this->bundles->rewrite($html, 'cms_index_index', 1));
        self::assertSame($html, $this->bundles->rewrite($html, self::ACTION, 2));
        $this->version = '43';
        self::assertSame($html, $this->bundles->rewrite($html, self::ACTION, 1));
    }

    public function testSingleScriptMinifiesAndMissingOutputKeepsOriginal(): void
    {
        $this->fixture('a.js', "/* comment */\nwindow.message = 'Bonjour';");
        self::assertSame(1, $this->builder->build($this->plan([$this->definition('js', ['a.js'])])));
        $output = json_decode($this->builtManifest(), true)['routes'][0]['bundles'][0]['output'];
        $file = $this->root . '/pub/static/' . $output;
        self::assertSame("window.message='Bonjour';", file_get_contents($file));
        $html = $this->html($this->script('a.js'));
        self::assertStringContainsString(self::BASE . $output, $this->bundles->rewrite($html, self::ACTION, 1));
        unlink($file);
        self::assertSame($html, $this->bundles->rewrite($html, self::ACTION, 1));
    }

    public function testOpaqueMarkupAndIncompatibleTagsKeepOriginal(): void
    {
        $this->fixture('a.js', 'window.a = 1;');
        $this->fixture('b.js', 'window.b = 2;');
        $this->builder->build($this->plan([$this->definition('js', ['a.js', 'b.js'])]));
        $first = $this->script('a.js');
        $second = $this->script('b.js');
        $opaque = [$first . $second];
        $container = [
            '<!--' . $opaque[0] . '-->',
            '<template>' . $opaque[0] . '</template>',
            '<noscript>' . $opaque[0] . '</noscript>',
            '<script>const text = \x27' . str_replace('</script>', '<\/script>', $opaque[0]) . '\x27;</script>',
            '<script><!-- <script></script>' . $opaque[0] . '--></script>',
            $first . '<!-- merchant marker -->' . $second,
            $first . '<script>window.check = true;</script>' . $second,
            $first . $this->script('b.js', ' async'),
            $first . $this->script('b.js', ' nonce="auth"'),
            $first . $this->script('b.js', ' integrity="sha256-demo"'),
            $first . $this->script('b.js', ' type="module"'),
            $first . $this->script('b.js', ' defer'),
            $first . $this->script('b.js', ' SRC="duplicate"'),
            $first . $this->script('b.js?v=42'),
            $first . str_replace(self::BASE, 'https://cdn.invalid/', $second),
            $first . $this->script('b.js', '', 'window.keep = true;'),
            $second . $first,
            'unexpected head text' . $first . $second
        ];
        foreach ($container as $head) {
            $html = $this->html($head);
            self::assertSame($html, $this->bundles->rewrite($html, self::ACTION, 1));
        }
    }

    public function testFontDisplayAddsOnlyMissingDescriptorsAndCanRunWithoutMinification(): void
    {
        $prefix = <<<'CSS'
/* @font-face { font-family: comment; } */
a { content: "@font-face { escaped quote: \"; font-display: block; }"; }
@font-face { font-family: "Main; display }"; src: url(../fonts/main.woff2) format("woff2"); }
@media screen {
    @FONT-FACE/* boundaries */{ /* font-display: swap; */ font-family: "Tête"; src: url(../fonts/[sample]/*font.woff2), local('Tête') }
    @font-face { src: url("data:font/woff2; }"); FONT-DISPLAY /* existing */ : block; }
}
CSS;
        $this->fixture('fonts.css', $prefix);
        foreach (['swap', 'optional', 'fallback'] as $strategy) {
            $bundle = $this->definition('css', ['fonts.css'], false) + ['font_display' => $strategy];
            self::assertSame(1, $this->builder->build($this->plan([$bundle])));
            $plan = json_decode($this->builtManifest(), true);
            $built = $plan['routes'][0]['bundles'][0];
            $output = file_get_contents($this->root . '/pub/static/' . $built['output']);
            $expected = str_replace(
                ['@font-face { font-family: "Main', '@FONT-FACE/* boundaries */{'],
                ['@font-face {font-display:' . $strategy . '; font-family: "Main',
                    '@FONT-FACE/* boundaries */{font-display:' . $strategy . ';'],
                $prefix
            );
            self::assertSame($expected, $output);
            self::assertSame($strategy, $built['font_display']);
            self::assertStringContainsString(
                self::BASE . $built['output'],
                $this->bundles->rewrite($this->html($this->style('fonts.css')), self::ACTION, 1)
            );
        }
        $previous = $this->builtManifest();
        $unsafeMinification = $this->definition('css', ['fonts.css']) + ['font_display' => 'swap'];
        $cssMinifier = $this->createStub(CSSmin::class);
        $cssMinifier->method('minify')->willReturn('@font-face{font-display:swap;src:url(incomplete.woff2}');
        $builder = new Builder(new Manifest(), $this->storage, new FontDisplay(), $cssMinifier, new JShrink());
        $tester = new CommandTester(new BuildCommand($builder));
        self::assertSame(1, $tester->execute(['--manifest' => $this->plan([$unsafeMinification])]));
        self::assertStringContainsString('unsupported or ambiguous font-face syntax', $tester->getDisplay());
        self::assertSame($previous, $this->builtManifest());

        $this->fixture('regular.css', str_replace('../fonts/[sample]/*font.woff2', '../fonts/example.woff2', $prefix));
        $minified = $this->definition('css', ['regular.css']) + ['font_display' => 'swap'];
        self::assertSame(1, $this->builder->build($this->plan([$minified])));
        $output = json_decode($this->builtManifest(), true)['routes'][0]['bundles'][0]['output'];
        $css = file_get_contents($this->root . '/pub/static/' . $output);
        self::assertSame(2, substr_count($css, 'font-display:swap'));
        self::assertStringContainsString('url(../fonts/main.woff2)', $css);
        self::assertStringContainsString('url(../fonts/example.woff2)', $css);
        self::assertMatchesRegularExpression('/font-display\s*:\s*block/i', $css);
        self::assertSame($prefix, file_get_contents($this->root . '/pub/static/' . self::PREFIX . 'fonts.css'));
    }

    public function testUnsupportedFontDisplayAndManifestUrisLeaveActivePlanIntact(): void
    {
        $this->fixture('fonts.css', '@font-face { font-family: A; }');
        $this->fixture('script.js', 'window.ready = true;');
        $this->builder->build($this->plan([$this->definition('css', ['fonts.css'])]));
        $previous = $this->builtManifest();
        $tester = new CommandTester(new BuildCommand($this->builder));
        foreach ([
            $this->definition('js', ['script.js']) + ['font_display' => 'swap'],
            $this->definition('css', ['fonts.css']) + ['font_display' => 'block'],
            $this->definition('css', ['fonts.css']) + ['font_display' => null],
        ] as $invalid) {
            self::assertSame(1, $tester->execute(['--manifest' => $this->plan([$invalid])]));
            self::assertStringContainsString('CSS font_display must be', $tester->getDisplay());
            self::assertSame($previous, $this->builtManifest());
        }
        foreach ([
            '@font-face { src: url("fonts.woff2");',
            '@font-face { font-\64 isplay: block; }',
            '@font-face nonsense { font-family: A; }',
            '@unknown { @font-face { font-family: A; } }',
            'p { --value: { @font-face { font-family: A; } } }',
        ] as $ambiguous) {
            $this->fixture('ambiguous.css', $ambiguous);
            $definition = $this->definition('css', ['ambiguous.css'], false) + ['font_display' => 'swap'];
            self::assertSame(1, $tester->execute(['--manifest' => $this->plan([$definition])]));
            self::assertStringContainsString('unsupported or ambiguous font-face syntax', $tester->getDisplay());
            self::assertSame($previous, $this->builtManifest());
        }
        foreach (['file://' . $this->plan([]), 'https://example.test/plan.json'] as $uri) {
            self::assertSame(1, $tester->execute(['--manifest' => $uri]));
            self::assertStringContainsString('Provide a local file path', $tester->getDisplay());
            self::assertSame($previous, $this->builtManifest());
        }
    }

    public function testInvalidBuildsLeaveActivePlanAndOriginalFilesIntact(): void
    {
        $this->fixture('ok.css', '.ok { color: blue; }');
        $this->fixture('import.css', '@import url(nested.css);');
        $this->fixture('encoded.css', '@\69 mport url(nested.css);');
        $this->fixture('strict.js', "'use strict'; window.strict = true;");
        $this->fixture('normal.js', 'window.strict = false;');
        symlink($this->root . '/pub/static/' . self::PREFIX . 'ok.css', $this->root . '/pub/static/'
            . self::PREFIX . 'alias.css');
        $this->builder->build($this->plan([$this->definition('css', ['ok.css'])]));
        $previous = $this->builtManifest();
        foreach ([
            $this->definition('css', ['../ok.css']),
            $this->definition('css', ['ok.css', 'sub/other.css']),
            $this->definition('css', ['ok.css', 'ok.css']),
            $this->definition('css', ['ok.css', 'missing.css']),
            $this->definition('css', ['ok.css', 'alias.css']),
            $this->definition('css', ['ok.css', 'import.css']),
            $this->definition('css', ['ok.css', 'encoded.css']),
            $this->definition('js', ['strict.js', 'normal.js']),
            $this->definition('css', ['ok.css']) + ['unknown' => 'flag']
        ] as $invalid) {
            $tester = new CommandTester(new BuildCommand($this->builder));
            self::assertSame(1, $tester->execute(['--manifest' => $this->plan([$invalid])]));
            self::assertSame($previous, $this->builtManifest());
        }
        self::assertSame('.ok { color: blue; }', file_get_contents($this->root . '/pub/static/' . self::PREFIX . 'ok.css'));
        self::assertSame(0, $this->builder->build($this->plan([])));
        $html = $this->html($this->style('ok.css'));
        self::assertSame($html, $this->bundles->rewrite($html, self::ACTION, 1));
    }

    private function fixture(string $name, string $contents): void
    {
        file_put_contents($this->root . '/pub/static/' . self::PREFIX . $name, $contents);
    }

    private function definition(string $type, array $names, bool $minify = true): array
    {
        return [
            'type' => $type,
            'minify' => $minify,
            'assets' => array_map(static fn (string $name): string => self::PREFIX . $name, $names)
        ];
    }

    private function plan(array $bundles): string
    {
        $path = $this->root . '/plan.json';
        $routes = $bundles === [] ? [] : [['store_id' => 1, 'action' => self::ACTION, 'bundles' => $bundles]];
        file_put_contents($path, json_encode(['version' => 1, 'routes' => $routes], JSON_THROW_ON_ERROR));
        return $path;
    }

    private function builtManifest(): string
    {
        return file_get_contents($this->root . '/var/kramkit-pagespeed/bundles.json');
    }

    private function html(string $head, string $body = ''): string
    {
        return '<!doctype html><html lang="fr"><head>' . $head . '</head><body>' . $body . '</body></html>';
    }

    private function style(string $file): string
    {
        return '<link rel="stylesheet" media="all" href="' . self::BASE . self::PREFIX . $file . '" />';
    }

    private function script(string $file, string $attributes = '', string $contents = ''): string
    {
        return '<script src="' . self::BASE . self::PREFIX . $file . '"' . $attributes . '>' . $contents . '</script>';
    }
}
