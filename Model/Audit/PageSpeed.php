<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Audit;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\HTTP\Client\Curl;

/** Only an explicit authorized admin action calls this client. */
class PageSpeed
{
    private const API = 'https://pagespeedonline.googleapis.com/pagespeedonline/v5/runPagespeed';
    private const MAX_BYTES = 8388608;

    public function __construct(private readonly Curl $client, private readonly DeploymentConfig $deployment)
    {
    }

    public function fetch(string $base, string $path, string $device): string
    {
        $base = rtrim($base, '/');
        $host = parse_url($base, PHP_URL_HOST);
        if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}(?:/[a-z0-9._/-]*)?$~iD', $base)
            || preg_match('~\.(?:test|invalid|example|internal|local|localhost|lan|home|localdomain)$~iD', $host)
            || !preg_match('~^/(?!/)[a-zA-Z0-9_./-]{0,510}$~D', $path) || str_contains($path, '..')
            || preg_match('~/(?:checkout|customer|wishlist|admin|rest|graphql|sales|payment)(?:/|$)~i', $path)
            || !in_array($device, ['desktop', 'mobile'], true)) {
            throw new \InvalidArgumentException('Use a public HTTPS storefront and a clean page path.');
        }
        $query = ['url' => $base . $path, 'strategy' => $device, 'category' => 'performance'];
        $key = trim((string)$this->deployment->get('kramkit_speed/pagespeed_api_key'));
        if ($key !== '') {
            $query['key'] = $key;
        }
        $this->client->setTimeout(45);
        $this->client->setOption(CURLOPT_CONNECTTIMEOUT, 5);
        $this->client->setOption(CURLOPT_FOLLOWLOCATION, false);
        $this->client->setOption(CURLOPT_MAXFILESIZE, self::MAX_BYTES);
        try {
            $this->client->get(self::API . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        } catch (\Throwable) {
            throw new \RuntimeException('PageSpeed Insights did not return a report.');
        }
        $body = $this->client->getBody();
        if ((int)$this->client->getStatus() !== 200 || !is_string($body) || strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException('PageSpeed Insights returned an unusable response.');
        }
        $report = json_decode($body, true, 128, JSON_THROW_ON_ERROR)['lighthouseResult'] ?? null;
        if (!is_array($report) || !empty($report['runtimeError'])) {
            throw new \RuntimeException('No Lighthouse report was returned.');
        }
        $reported = $report['configSettings']['formFactor'] ?? $report['configSettings']['emulatedFormFactor'] ?? $device;
        if (!is_string($reported) || strtolower($reported) !== $device) {
            throw new \RuntimeException('The device in the report differs from the requested strategy.');
        }
        $report['configSettings']['formFactor'] = $device;
        return json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
