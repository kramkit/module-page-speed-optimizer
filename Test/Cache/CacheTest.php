<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Cache;

use KramKit\PageSpeedOptimizer\Model\Cache\Cloudflare;
use KramKit\PageSpeedOptimizer\Model\Cache\PublicHttp;
use KramKit\PageSpeedOptimizer\Model\Cache\PublicPaths;
use KramKit\PageSpeedOptimizer\Model\Cache\State;
use KramKit\PageSpeedOptimizer\Model\Cache\Warmer;
use KramKit\PageSpeedOptimizer\Model\Cache\WarmResponse;
use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Route\ConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\PageCache\Model\Config as PageCacheConfig;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;

final class CacheTest extends TestCase
{
    public function testApprovedPathsExcludeStorefrontActionsAndTheConfiguredAdminRoute(): void
    {
        $paths = $this->paths($this->config(['paths' => "/\n/cafés.html\n/promo/private_admin\n/deals/export\n/sale/"]));
        self::assertSame(['/', '/caf%C3%A9s.html', '/sale/'], $paths->approved(3));
        $store = $this->store();
        self::assertSame('https://shop.example.com/shop/en', $paths->base($store));
        self::assertSame('/caf%C3%A9s.html', $paths->observedPath($store, '/shop/en/cafés.html'));
        self::assertNull($paths->observedPath($store, '/shop/fr/cafés.html'));
        self::assertNull($paths->observedPath($store, '/shop/en/cafés.html?price=100'));
        self::assertNull($paths->base($this->store('https://other.example.com/shop/en/')));
        self::assertNull($paths->base($this->store('https://shop.example.com/admin')));
        self::assertNull($paths->base($this->store('https://shop.example.com/shop/en/', '{{base_url}}')));
    }

    public function testRejectsUnsafePathsAndDnsAddresses(): void
    {
        foreach ([
            '//cdn.example.com/item', 'https://shop.example.com/item', '/a/%2f/b', '/a/%5c/b', '/a/%252e%252e/',
            '/a//b', '/a/../b', '/a/%2e%2e/b', '/a/./b', '/a#b', '/a?b', '/x;param=y', '/x.php/foo',
            '/%63heckout/cart', '/Customer/account/', '/.well-known', '/rest/V1', '/a/%00/b', '/a%0db',
            '/foo/%E9', '/' . str_repeat('x', 512)
        ] as $invalid) {
            self::assertFalse(PublicPaths::validList($invalid), $invalid);
        }
        self::assertFalse(PublicPaths::validList(implode("\n", array_map(static fn(int $i): string => '/a-' . $i, range(1, 101)))));
        foreach (['0x7f000001', '127.1', 'internal.test', 'some.local', 'localhost', 'shop.example.com.', 'test@foo.com'] as $name) {
            self::assertFalse(PublicHttp::validHost($name), $name);
        }
        foreach ([
            '127.0.0.1', '10.0.0.1', '100.64.1.1', '169.254.169.254', '172.16.0.1', '192.168.1.1', '198.18.0.1',
            '224.0.0.1', '240.0.0.1', '::1', '::ffff:127.0.0.1', 'fe80::1', 'fc00::1', '2002:7f00:1::1', '64:ff9b::a00:1'
        ] as $unsafe) {
            self::assertNull(PublicHttp::publicAddress(['8.8.8.8', $unsafe]), $unsafe);
        }
        self::assertSame('2606:4700:4700::1111', PublicHttp::publicAddress(['2606:4700:4700::1111']));
    }

    public function testWarmerUsesPopularityWithinLastAttemptBucketsAndStopsOnThrottling(): void
    {
        $config = $this->config(['enabled' => '1', 'paths' => "/a\n/b\n/c\n/d", 'popularity' => '1', 'limit' => '3']);
        $hour = intdiv(time(), 3600);
        $state = $this->createMock(State::class);
        $state->method('load')->willReturnCallback(static fn(int $store, string $kind, string $path = '') => match ($kind) {
            'traffic' => [$hour => match ($path) { '/a' => 999, '/c' => 10, '/d' => 15, default => 1 }],
            'warm' => $path === '/a' ? ['time' => time()] : [],
            default => []
        });
        $writes = [];
        $state->expects(self::exactly(2))->method('save')->willReturnCallback(
            static function (int $id, string $kind, array $data, string $path = '', int $lifetime = 604800) use (&$writes): void {
                $writes[] = [$id, $kind, $data, $path, $lifetime];
            }
        );
        $http = $this->createMock(PublicHttp::class);
        $http->expects(self::once())->method('resolve')->with('shop.example.com')->willReturn('8.8.8.8');
        $http->expects(self::once())->method('send')->with('https://shop.example.com/shop/en/d', '8.8.8.8')->willReturn([
            'code' => 429, 'headers' => ['retry-after' => '1800'], 'body' => '', 'error' => false
        ]);
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with(Warmer::LOCK, 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with(Warmer::LOCK)->willReturn(true);
        $warmer = new Warmer($config, $this->pageCache(), $this->paths($config), $http, $state, $lock);
        $result = $warmer->run($this->store());
        self::assertSame('cooldown', $result['state']);
        self::assertSame(['/d'], array_keys($result['rows']));
        self::assertSame('rate-limited', $result['rows']['/d']['outcome']);
        self::assertSame('cooldown', $writes[1][1]);
        self::assertSame(1800, $writes[1][4]);
    }

    public function testDisabledWarmerAndReadOnlyStatusDoNotResolveOrSendRequests(): void
    {
        $config = $this->config(['paths' => '/']);
        $state = $this->createStub(State::class);
        $state->method('load')->willReturn([]);
        $http = $this->createMock(PublicHttp::class);
        $http->expects(self::never())->method('resolve');
        $http->expects(self::never())->method('send');
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        $warmer = new Warmer($config, $this->pageCache(), $this->paths($config), $http, $state, $lock);
        self::assertSame(['/'=> []], $warmer->status(3));
        self::assertSame(['state' => 'disabled', 'rows' => []], $warmer->run($this->store()));
    }

    public function testCloudflareSendsExactlyOneConfirmedApprovedUrlToTheFixedApi(): void
    {
        $zone = str_repeat('e', 32);
        $token = str_repeat('x', 40);
        $config = $this->config([
            'cloudflare_enabled' => '1', 'cloudflare_zone' => $zone,
            'cloudflare_token' => 'ciphertext', 'paths' => '/item.html'
        ]);
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->expects(self::once())->method('decrypt')->with('ciphertext')->willReturn($token);
        $http = $this->createMock(PublicHttp::class);
        $http->expects(self::once())->method('resolve')->with('api.cloudflare.com')->willReturn('8.8.8.8');
        $http->expects(self::once())->method('send')->with(
            'https://api.cloudflare.com/client/v4/zones/' . $zone . '/purge_cache',
            '8.8.8.8', 5000,
            '{"files":["https://shop.example.com/shop/en/item.html"]}',
            $token
        )->willReturn(['code' => 200, 'headers' => [], 'body' => '{"success":true}', 'error' => false]);
        $cloudflare = new Cloudflare($config, $this->paths($config), $http, $encryptor);
        self::assertFalse($cloudflare->purge($this->store(), '/item.html', false));
        self::assertFalse($cloudflare->purge($this->store(), '/item.html?next=xyz', true));
        self::assertFalse($cloudflare->purge($this->store(), 'https://other.example.com/item.html', true));
        self::assertTrue($cloudflare->purge($this->store(), '/item.html', true));
    }

    public function testCacheSignalsReportLayersSeparatelyAndIgnoreUnknownHeaderValues(): void
    {
        $row = WarmResponse::summarize(['code' => 200, 'error' => false, 'headers' => [
            'content-type' => 'text/html; charset=UTF-8', 'content-encoding' => 'br', 'age' => '24',
            'cf-cache-status' => 'HIT', 'x-magento-cache-debug' => 'MISS', 'x-cache' => 'MISS, unrecognized'
        ]]);
        self::assertSame('html', $row['outcome']);
        self::assertSame('Brotli', $row['encoding']);
        self::assertSame(24, $row['age']);
        self::assertSame(['Magento' => 'MISS', 'Cloudflare' => 'HIT'], $row['providers']);
        $unknown = WarmResponse::summarize(['code' => 200, 'error' => false, 'headers' => [
            'content-type' => 'text/html', 'content-encoding' => 'gzip'
        ]]);
        self::assertSame('Gzip', $unknown['encoding']);
        self::assertSame([], $unknown['providers']);
        self::assertSame('redirect', WarmResponse::summarize(['code' => 302, 'error' => false, 'headers' => []])['outcome']);
    }

    public function testCookieFreeWarmFailuresStaySeparateFromOtherCacheLayers(): void
    {
        $response = ['code' => 200, 'error' => false, 'vary_cookie' => true, 'headers' => [
            'content-type' => 'text/html', 'x-magento-cache-debug' => 'MISS', 'cf-cache-status' => 'HIT',
            'set-cookie' => 'X-Magento-Vary=private-value'
        ]];
        $first = WarmResponse::summarize($response);
        $second = WarmResponse::summarize($response, $first);
        self::assertTrue($second['vary_cookie']);
        self::assertSame(2, $second['misses']);
        self::assertStringNotContainsString('private-value', json_encode($second, JSON_THROW_ON_ERROR));
        self::assertSame(0, WarmResponse::summarize(['error' => true] + $response, $second)['misses']);
        foreach (['HIT', 'BYPASS', ''] as $status) {
            $response['headers']['x-magento-cache-debug'] = $status;
            self::assertSame(0, WarmResponse::summarize($response, $second)['misses']);
        }
    }

    private function config(array $values): Config
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(
            static fn(string $path) => $values[substr($path, strlen('kramkit_speed/cache/'))] ?? ''
        );
        return new Config($scope);
    }

    private function paths(Config $config): PublicPaths
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnCallback(static fn(string $path) => $path === 'backend/frontName' ? 'private_admin' : null);
        $routes = $this->createStub(ConfigInterface::class);
        $routes->method('getRouteByFrontName')->willReturnCallback(static fn(string $front) => $front === 'deals' ? 'deals' : false);
        return new PublicPaths($config, $deployment, $routes);
    }

    private function store(string $link = 'https://shop.example.com/shop/en/', string $root = 'https://shop.example.com/shop/'): Store
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(3);
        $store->method('getIsActive')->willReturn(true);
        $store->method('getBaseUrl')->willReturn($link);
        $store->method('getConfig')->willReturn($root);
        return $store;
    }

    private function pageCache(): PageCacheConfig
    {
        $fpc = $this->createStub(PageCacheConfig::class);
        $fpc->method('isEnabled')->willReturn(true);
        return $fpc;
    }
}
