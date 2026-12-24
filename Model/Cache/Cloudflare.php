<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Cache;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\Store;

class Cloudflare
{
    private const API_HOST = 'api.cloudflare.com';

    public function __construct(
        private readonly Config $config,
        private readonly PublicPaths $paths,
        private readonly PublicHttp $http,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function enabled(int $storeId): bool
    {
        return $this->config->flag('cache/cloudflare_enabled', $storeId);
    }

    public function purge(Store $store, string $path, bool $confirmed): bool
    {
        $id = (int)$store->getId();
        if (!$confirmed || $id < 1 || !$store->getIsActive() || !$this->enabled($id)
            || !in_array($path, $this->paths->approved($id), true)
        ) {
            return false;
        }
        $qualified = $this->paths->base($store);
        $zone = $this->config->value('cache/cloudflare_zone', $id);
        if ($qualified === null || !preg_match('/\A[a-f0-9]{32}\z/', $zone)) {
            return false;
        }
        $token = $this->encryptor->decrypt($this->config->value('cache/cloudflare_token', $id));
        if (!is_string($token) || !preg_match('/\A[A-Za-z0-9_-]{20,128}\z/', $token)) {
            return false;
        }
        $address = $this->http->resolve(self::API_HOST);
        if ($address === null) {
            return false;
        }
        $payload = json_encode(['files' => [$qualified . $path]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $response = $this->http->send('https://' . self::API_HOST . '/client/v4/zones/' . $zone . '/purge_cache', $address, 5000, $payload, $token);
        if ($response['error'] || $response['code'] < 200 || $response['code'] >= 300) {
            return false;
        }
        $result = json_decode($response['body'], true);
        return ($result['success'] ?? false) === true;
    }
}
