<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Plugin;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Html\Optimizer;
use KramKit\PageSpeedOptimizer\Model\Html\OptimizerFactory;
use KramKit\PageSpeedOptimizer\Model\Samples;
use KramKit\PageSpeedOptimizer\Model\Vitals\TagFactory;
use KramKit\PageSpeedOptimizer\Model\Media\InterestFactory;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Asset\Repository;
use Magento\Framework\View\Result\Page;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class OptimizePage
{
    public function __construct(
        private readonly Config $config,
        private readonly Request $request,
        private readonly StoreManagerInterface $stores,
        private readonly OptimizerFactory $optimizerFactory,
        private readonly Repository $assets,
        private readonly Samples $samples,
        private readonly InterestFactory $interestFactory,
        private readonly TagFactory $tagFactory,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterRenderResult(Page $subject, ResultInterface $result, ResponseInterface $response): ResultInterface
    {
        if (!$response instanceof Http || $response->getHttpResponseCode() !== 200 || !$this->request->isGet()
            || $this->request->isAjax() || $response->getHeader('Content-Encoding')
            || $response->getHeader('Content-Disposition') || $response->getHeader('ETag')) {
            return $result;
        }
        $type = $response->getHeader('Content-Type');
        if ($type && !preg_match('~^text/html(?:;|$)~i', $type->getFieldValue())) {
            return $result;
        }
        try {
            $store = (int)$this->stores->getStore()->getId();
            $mode = $this->config->value('general/mode', $store);
            $action = $this->request->getFullActionName();
            if (!in_array($mode, ['preview', 'live'], true)
                || !$this->config->eligible($action, $store, $this->request->getOriginalPathInfo())) {
                return $result;
            }
            $html = (string)$response->getContent();
            if ($html === '' || strlen($html) > Optimizer::MAX_BYTES) {
                $this->samples->record($store, $action, $mode, [], 'size');
                return $result;
            }
            $url = '';
            if ($this->config->flag('general/restore', $store) || $this->config->flag('loading/background', $store)
                || $this->config->flag('loading/embeds', $store) || $this->config->flag('media/blur', $store)
                || $this->config->value('assets/delay', $store) !== '') {
                $url = $this->assets->getUrl('KramKit_PageSpeedOptimizer::js/delivery.js');
            }
            try {
                $pass = $this->optimizerFactory->create()->run($html, $action, $store, $url);
            } catch (\UnexpectedValueException) {
                $this->samples->record($store, $action, $mode, [], 'markup');
                return $result;
            }
            $this->samples->record($store, $action, $mode, $pass['stats'], $pass['stats'] ? 'ready' : 'markup');
            if (!empty($pass['viewed'])) {
                $this->interestFactory->create()->record($store, $action, $pass['viewed']);
            }
            if ($mode === 'live' && $pass['stats'] && $this->config->flag('vitals/enabled', $store)) {
                $tag = $this->tagFactory->create()->render($store, $action);
                if ($tag !== '' && preg_match('~</body\s*>\s*(?:</html\s*>)?\s*$~iD', $pass['html'], $end, PREG_OFFSET_CAPTURE)) {
                    $pass['html'] = substr_replace($pass['html'], $tag, $end[0][1], 0);
                }
            }
            if ($mode === 'live' && $pass['html'] !== $html) {
                $response->clearHeader('Content-Length');
                $response->setBody($pass['html']);
            }
        } catch (\Throwable $error) {
            $this->logger->warning('Storefront optimization skipped.', ['exception' => $error]);
        }
        return $result;
    }
}
