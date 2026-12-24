<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Audit;

use KramKit\PageSpeedOptimizer\Model\Audit\PageSpeed;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\HTTP\Client\Curl;
use PHPUnit\Framework\TestCase;

class PageSpeedTest extends TestCase
{
    public function testExplicitPublicCheckUsesFixedEndpointAndSelectedStrategy(): void
    {
        $curl = $this->createMock(Curl::class);
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn('sample-key');
        $curl->expects(self::once())->method('get')->with(self::callback(static function ($uri) {
            parse_str(parse_url($uri, PHP_URL_QUERY), $args);
            return str_starts_with($uri, 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed?')
                && $args === [
                    'url' => 'https://www.example.org/store/catalog/shoes',
                    'strategy' => 'mobile', 'category' => 'performance', 'key' => 'sample-key'
                ];
        }));
        $curl->method('getBody')->willReturn(file_get_contents(__DIR__ . '/fixtures/mobile.json'));
        $curl->method('getStatus')->willReturn(200);
        $body = (new PageSpeed($curl, $config))->fetch('https://www.example.org/store/', '/catalog/shoes', 'mobile');
        $result = json_decode($body, true, 128, JSON_THROW_ON_ERROR);
        self::assertSame('mobile', $result['configSettings']['formFactor']);
        self::assertSame(0.94, $result['categories']['performance']['score']);
    }

    public function testPrivateOrInvalidTargetsNeverReachTheHttpClient(): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->expects(self::never())->method('get');
        $service = new PageSpeed($curl, $this->createStub(DeploymentConfig::class));
        foreach ([
            ['http://shop.example.org/', '/'], ['https://localhost/', '/'], ['https://127.0.0.1/', '/'],
            ['https://shop.test/', '/'], ['https://shop.example.org/', '//example.net/page'],
            ['https://shop.example.org/', '/sale?token=abc'], ['https://shop.example.org/', '/customer/account/'],
            ['https://shop.example.org/', '/a/../secret'], ['https://shop.example.org/', '/%2fother']
        ] as [$base, $path]) {
            try {
                $service->fetch($base, $path, 'mobile');
                self::fail('Unexpected target accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function testTransportExceptionDoesNotExposeAKey(): void
    {
        $client = $this->createStub(Curl::class);
        $client->method('get')->willThrowException(new \RuntimeException('request failed with an API key'));
        $service = new PageSpeed($client, $this->createStub(DeploymentConfig::class));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('PageSpeed Insights did not return a report.');
        $service->fetch('https://www.example.org/', '/', 'desktop');
    }
}
