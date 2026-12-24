<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Controller\Beacon;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Vitals\Metrics;
use KramKit\PageSpeedOptimizer\Model\Vitals\Storage;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Store\Model\StoreManagerInterface;

class Index implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly ResultFactory $results,
        private readonly Validator $formKey,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Metrics $metrics,
        private readonly Storage $storage
    ) {
    }

    public function execute(): Raw
    {
        /** @var Raw $result */
        $result = $this->results->create(ResultFactory::TYPE_RAW);
        $result->setContents('')->setHeader('Cache-Control', 'no-store', true);
        $storeId = (int)$this->stores->getStore()->getId();
        if ($storeId <= 0 || !$this->config->flag('vitals/enabled', $storeId)
            || $this->config->value('general/mode', $storeId) !== 'live') {
            return $result->setHttpResponseCode(404);
        }
        if (!$this->sameOrigin()) {
            return $result->setHttpResponseCode(403);
        }
        $type = strtolower(trim(explode(';', (string)$this->request->getHeader('Content-Type'), 2)[0]));
        $form = $this->request->getPostValue();
        $postedKey = $form['form_key'] ?? null;
        if ($type !== 'application/x-www-form-urlencoded'
            || (int)$this->request->getHeader('Content-Length') > 512 || strlen((string)$this->request->getContent()) > 512
            || $this->request->getQueryValue() || !is_string($postedKey) || !preg_match('/^[a-zA-Z0-9]{16}$/D', $postedKey)
            || $postedKey !== $this->request->getParam('form_key') || !$this->formKey->validate($this->request)) {
            return $result->setHttpResponseCode(400);
        }
        $beacon = $this->metrics->beacon($form);
        $action = $beacon ? array_search($beacon['page'], Config::ACTIONS, true) : false;
        if ($action === false || $this->config->eager($action, $storeId) < 0) {
            return $result->setHttpResponseCode(400);
        }
        try {
            $accepted = $this->storage->record($storeId, $beacon);
        } catch (\RuntimeException | \JsonException $error) {
            return $result->setHttpResponseCode(503);
        }
        return $result->setHttpResponseCode($accepted ? 204 : 429);
    }

    private function sameOrigin(): bool
    {
        $origin = $this->request->getHeader('Origin');
        $site = $this->request->getHeader('Sec-Fetch-Site');
        $host = $this->request->getHttpHost(false);
        if (!is_string($origin) || !$host || ($site && $site !== 'same-origin')) {
            return false;
        }
        $scheme = $this->request->getScheme();
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $authority = parse_url($scheme . '://' . $host);
        $parts = parse_url($origin);
        return is_array($authority) && is_array($parts) && ($parts['scheme'] ?? null) === $scheme
            && isset($authority['host'], $parts['host']) && strcasecmp($parts['host'], $authority['host']) === 0
            && ($parts['port'] ?? $defaultPort) === ($authority['port'] ?? $defaultPort)
            && !array_diff_key($parts, array_flip(['scheme', 'host', 'port']));
    }
}
