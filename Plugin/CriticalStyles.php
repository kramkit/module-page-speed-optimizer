<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Plugin;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Asset\File\NotFoundException;
use Magento\Framework\View\Asset\Repository;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Theme\Block\Html\Header\CriticalCss;
use Psr\Log\LoggerInterface;

/** Add small theme-owned styles inside the existing native critical CSS block. */
class CriticalStyles
{
    public function __construct(
        private readonly Config $config,
        private readonly Http $request,
        private readonly StoreManagerInterface $stores,
        private readonly Repository $assets,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterGetCriticalCssData(CriticalCss $subject, mixed $result): mixed
    {
        try {
            $store = (int)$this->stores->getStore()->getId();
            $action = $this->request->getFullActionName();
            if ($this->config->value('general/mode', $store) !== 'live'
                || !$this->config->flag('assets/critical', $store)
                || !$this->request->isGet() || $this->request->isAjax()
                || !$this->config->eligible($action, $store, $this->request->getOriginalPathInfo())) {
                return $result;
            }
            $asset = $this->assets->createAsset('css/kramkit/' . Config::ACTIONS[$action] . '.css');
            $file = $asset->getSourceFile();
            if (!is_file($file) || !is_readable($file) || filesize($file) > 16384
                || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'css') {
                return $result;
            }
            $css = file_get_contents($file, false, null, 0, 16385);
            if (!$css || strlen($css) > 16384 || !preg_match('//u', $css)
                || preg_match('~</|@import|@charset|url\s*\(~i', $css)) {
                return $result;
            }
            return (string)$result . "\n" . trim($css);
        } catch (NotFoundException) {
            return $result;
        } catch (\Throwable $error) {
            $this->logger->warning('Theme critical CSS was skipped.', ['exception' => $error]);
            return $result;
        }
    }
}
