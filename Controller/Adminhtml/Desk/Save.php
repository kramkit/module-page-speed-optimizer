<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Controller\Adminhtml\Desk;

use KramKit\PageSpeedOptimizer\Model\Audit\History;
use KramKit\PageSpeedOptimizer\Model\Audit\PageSpeed;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Release\Profiles;
use KramKit\PageSpeedOptimizer\Model\Release\Revisions;
use KramKit\PageSpeedOptimizer\Model\Html\ThirdParty;
use KramKit\PageSpeedOptimizer\Model\Media\Batch;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_PageSpeedOptimizer::view';

    public function __construct(
        Action\Context $context,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly Profiles $profiles,
        private readonly Revisions $revisions,
        private readonly Session $session,
        private readonly Batch $batch,
        private readonly History $history,
        private readonly PageSpeed $pageSpeed,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $store = (int)$request->getPostValue('store');
        $task = $request->getPostValue('task');
        $permission = match ($task) {
            'apply', 'profile', 'undo', 'scripts' => 'config',
            'import' => 'import',
            'measure' => 'measure',
            'prepare', 'estimate' => 'media',
            default => ''
        };
        try {
            if (!$permission || !$this->_authorization->isAllowed('KramKit_PageSpeedOptimizer::' . $permission)
                || $store < 1 || !$this->stores->getStore($store)->getId()) {
                throw new LocalizedException(__('This action is unavailable for the selected store view.'));
            }
            if ($permission === 'config') {
                $this->release($store, $task);
            } elseif ($task === 'measure') {
                $this->measure($store);
            } elseif ($task === 'import') {
                $this->import($store);
            } else {
                $this->prepare($store, $task === 'estimate');
            }
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (\Throwable $error) {
            $this->logger->error('Page speed workspace operation failed.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('The operation failed. Review the Magento log for details.'));
        }
        $panel = match ($task) {
            'profile' => 'optimization', 'undo' => 'history', 'scripts' => 'scripts',
            'prepare', 'estimate' => 'media', 'import', 'measure' => 'lab', default => 'overview'
        };
        return $this->resultRedirectFactory->create()->setPath('*/*/index', ['store' => $store, 'panel' => $panel]);
    }

    private function release(int $store, string $task): void
    {
        $request = $this->getRequest();
        $token = (string)$request->getPostValue('token');
        $actor = (int)$this->session->getUser()->getId();
        $baseline = null;
        if ($task === 'undo') {
            $id = $this->revisions->restore($store, $actor, $token, (int)$request->getPostValue('revision'));
        } else {
            if ($task === 'scripts') {
                $values = [];
                $used = [];
                foreach (['defer', 'async', 'footer', 'delay'] as $strategy) {
                    $lines = trim((string)$request->getPostValue($strategy));
                    foreach (array_filter(array_map('trim', explode("\n", $lines)), 'strlen') as $url) {
                        if (ThirdParty::protectedScript($url) || isset($used[$url]) || str_contains($url, '?')) {
                            throw new LocalizedException(__('Remove protected, duplicate or query-bearing script entries.'));
                        }
                        $used[$url] = true;
                    }
                    $values['assets/' . $strategy] = $lines;
                }
                $operation = 'script rules';
            } elseif ($task === 'profile') {
                $name = (string)$request->getPostValue('profile');
                $custom = (array)$request->getPostValue('custom', []);
                $values = $this->profiles->select($name, $custom);
                $operation = $name . ' profile';
                $values['general/mode'] = (string)$request->getPostValue('mode');
                if (!in_array($values['general/mode'], ['preview', 'live'], true)) {
                    throw new LocalizedException(__('Choose Preview or Live for the new profile.'));
                }
            } else {
                $operation = 'delivery mode';
                $values = ['general/mode' => (string)$request->getPostValue('mode')];
            }
            $watch = (string)$request->getPostValue('baseline');
            if ($watch !== '' && ($values['general/mode'] ?? '') === 'live') {
                foreach ($this->history->recent($store) as $report) {
                    if ($watch === $report['id']) {
                        $baseline = $report;
                        break;
                    }
                }
                if (!$baseline) {
                    throw new LocalizedException(__('The selected baseline is no longer available.'));
                }
            }
            $id = $this->revisions->apply($store, $actor, $token, $operation, $values, $baseline);
        }
        $this->messageManager->addSuccessMessage(
            __('Saved revision %1 and refreshed Magento page cache. Purge any separate edge HTML cache.', $id)
        );
    }

    private function evaluate(int $store, array $report): void
    {
        if (!$this->_authorization->isAllowed('KramKit_PageSpeedOptimizer::config')) {
            return;
        }
        try {
            $review = $this->revisions->reviewResult($store, $report);
            if ($review['status'] === 'rolled_back') {
                $this->messageManager->addWarningMessage(
                    __('Two regressions triggered recovery. The prior delivery settings were restored. Check edge caches.')
                );
            } elseif (in_array($review['status'], ['stale', 'unavailable'], true)) {
                $this->messageManager->addWarningMessage(
                    __('Recovery is paused. Check the baseline and the most recent settings in History & Rollback.')
                );
            } elseif ($review['status'] === 'observed' && $review['guard']['misses'] === 1) {
                $this->messageManager->addWarningMessage(
                    __('The report exceeded the pinned limits. Another matching regression will restore the previous settings.')
                );
            }
        } catch (\Throwable $error) {
            $this->logger->warning('The page speed recovery check failed.', ['exception' => $error]);
            $this->messageManager->addWarningMessage(
                __('Report saved. Recovery could not run. Check the latest settings and deployment locks.')
            );
        }
    }

    private function measure(int $store): void
    {
        if (!$this->config->flag('budget/remote', $store) || !$this->getRequest()->getPostValue('public_page')) {
            throw new LocalizedException(__('Confirm the page is public and enable manual PageSpeed checks for this store.'));
        }
        $base = $this->stores->getStore($store)->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_LINK, true);
        try {
            $report = $this->pageSpeed->fetch(
                $base,
                trim((string)$this->getRequest()->getPostValue('path')),
                (string)$this->getRequest()->getPostValue('device')
            );
            $result = $this->history->import($report, $store);
        } catch (\InvalidArgumentException) {
            throw new LocalizedException(__('Check the public HTTPS store URL, page path, device and report format.'));
        } catch (\Throwable) {
            throw new LocalizedException(__('The check failed. Verify the API quota, site availability and storage, or import a local JSON report.'));
        }
        $this->evaluate($store, $result);
        $this->messageManager->addSuccessMessage(__('PageSpeed Insights report added to performance budgets.'));
    }

    private function import(int $store): void
    {
        $file = $this->getRequest()->getFiles('report');
        if (!$file || ($file['error'] ?? null) !== UPLOAD_ERR_OK
            || ($file['size'] ?? PHP_INT_MAX) > History::MAX_JSON_BYTES
            || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new LocalizedException(__('Choose a Lighthouse JSON report within the upload limit of 8 MiB.'));
        }
        $json = @file_get_contents($file['tmp_name'], false, null, 0, History::MAX_JSON_BYTES + 1);
        if ($json === false || strlen($json) > History::MAX_JSON_BYTES) {
            throw new LocalizedException(__('Choose a Lighthouse JSON report within the upload limit of 8 MiB.'));
        }
        try {
            $result = $this->history->import($json, $store);
        } catch (\InvalidArgumentException | \JsonException) {
            throw new LocalizedException(__('The file must include a page URL, device, performance score, LCP, CLS and TBT.'));
        }
        $this->evaluate($store, $result);
        $this->messageManager->addSuccessMessage($result['passed']
            ? __('Report imported. All performance checks passed.')
            : __('Report imported. Review the highlighted budgets and regressions.'));
    }

    private function prepare(int $store, bool $dry): void
    {
        $limit = max(1, min(100, (int)$this->config->value('media/limit', $store)));
        $stats = $this->batch->run($store, $limit, $dry);
        if ($stats['locked'] || !$stats['available']) {
            throw new LocalizedException(__('The media worker is busy or GD is unavailable. Check the worker status and try again.'));
        }
        $this->messageManager->addNoticeMessage(__(
            '%1 · %2 images processed, %3 converted, %4 files generated, %5 errors.',
            $dry ? __('Dry run, no files published') : __('Batch finished'),
            $stats['processed'], $stats['converted'], $stats['generated'], $stats['errors']
        ));
    }
}
