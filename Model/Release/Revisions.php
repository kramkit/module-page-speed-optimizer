<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Release;

use KramKit\PageSpeedOptimizer\Model\Audit\History;
use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class Revisions
{
    private const TABLE = 'kramkit_speed_revision';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly Profiles $profiles,
        private readonly WriterInterface $writer,
        private readonly SettingChecker $checker,
        private readonly LockManagerInterface $locks,
        private readonly StoreManagerInterface $stores,
        private readonly ReinitableConfigInterface $scope,
        private readonly TypeListInterface $cache,
        private readonly Guard $guard,
        private readonly History $history
    ) {
    }

    public function recent(int $storeId, int $limit = 20): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll($db->select()->from($this->resource->getTableName(self::TABLE))
            ->where('store_id = ?', $storeId)->order('revision_id DESC')->limit(min(50, max(1, $limit))));
        foreach ($rows as &$row) {
            $row['snapshot'] = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR);
            $row['guard'] = $row['guard'] ? json_decode($row['guard'], true, 16, JSON_THROW_ON_ERROR) : null;
        }
        return $rows;
    }

    public function state(int $storeId): array
    {
        $raw = $this->overrides($storeId);
        $values = [];
        foreach (Profiles::MANAGED as $path) {
            $values[$path] = $this->config->value($path, $storeId);
        }
        return ['values' => $values, 'overrides' => $raw, 'token' => $this->digest($raw, $values)];
    }

    public function matchesRevision(string $fingerprint, array $state): bool
    {
        if (hash_equals($state['token'], $fingerprint)) {
            return true;
        }

        // Revisions saved before the adaptive setting tracked the other managed fields.
        if (($state['values']['general/adaptive'] ?? null) !== '0' || isset($state['overrides']['general/adaptive'])) {
            return false;
        }
        $values = $state['values'];
        unset($values['general/adaptive']);
        return hash_equals($this->digest($state['overrides'], $values), $fingerprint);
    }

    public function apply(
        int $storeId,
        int $actor,
        string $token,
        string $operation,
        array $values,
        ?array $baseline = null
    ): int {
        $this->profiles->validate($values);
        return $this->locked($storeId, function () use ($storeId, $actor, $token, $operation, $values, $baseline) {
            $state = $this->state($storeId);
            $this->check($token, $state);
            $guard = null;
            if ($baseline !== null) {
                if (($values['general/mode'] ?? '') !== 'live') {
                    throw new LocalizedException(__('Choose Live for a monitored release.'));
                }
                if ($state['values']['general/mode'] === 'live'
                    && (count($values) !== count(Profiles::OPTIONS) + 1 || array_diff(Profiles::OPTIONS, array_keys($values)))) {
                    throw new LocalizedException(__('Select a complete profile for a monitored change while Live.'));
                }
                $limit = $this->config->value('budget/regression', $storeId);
                $guard = $this->guard->begin($baseline, $storeId, is_numeric($limit) ? (float)$limit : 10.0, time());
            }
            return $this->write($storeId, $actor, $state, $operation, $values, $guard);
        });
    }

    public function restore(int $storeId, int $actor, string $token, int $revisionId): int
    {
        return $this->locked($storeId, function () use ($storeId, $actor, $token, $revisionId) {
            $item = $this->recent($storeId, 1)[0] ?? null;
            if (!$item || (int)$item['revision_id'] !== $revisionId) {
                throw new LocalizedException(__('Only the latest unchanged revision can be undone.'));
            }
            $state = $this->state($storeId);
            $this->check($token, $state);
            return $this->undo($storeId, $item, $actor, $state);
        });
    }

    /** Only callers with configuration rights may submit reports to the rollback guard. */
    public function review(int $storeId, array $report): bool
    {
        return $this->reviewResult($storeId, $report)['status'] === 'rolled_back';
    }

    /** Returns the result of reviewing an imported report with an authorized caller. */
    public function reviewResult(int $storeId, array $report): array
    {
        return $this->locked($storeId, function () use ($storeId, $report) {
            $item = $this->recent($storeId, 1)[0] ?? null;
            $watch = $item['guard'] ?? null;
            $result = ['status' => 'inactive', 'revision_id' => null, 'recovery_id' => null, 'guard' => null];
            if (!$watch || ($watch['status'] ?? 'active') !== 'active') {
                return $result;
            }

            $id = (int)$item['revision_id'];
            $result['revision_id'] = $id;
            $result['guard'] = $watch;
            $now = time();
            if ($watch['expires'] <= $now) {
                $result['status'] = 'expired';
                return $result;
            }
            $state = $this->state($storeId);
            if (!$this->matchesRevision($item['fingerprint'], $state)) {
                $result['status'] = 'stale';
                return $result;
            }
            $watch = $this->pinnedGuard($watch, $storeId);
            if ($watch === null) {
                $result['status'] = 'unavailable';
                return $result;
            }
            $guard = $this->guard->evaluate($watch, $report, $now);
            if ($guard === $watch) {
                $result['status'] = 'skipped';
                return $result;
            }
            if ($guard['misses'] >= 2) {
                $guard['status'] = 'recovered';
                $guard['recovered_from'] = $id;
                $recoveryId = $this->undo($storeId, $item, 0, $state, $guard);
                return [
                    'status' => 'rolled_back', 'revision_id' => $id, 'recovery_id' => $recoveryId,
                    'guard' => $guard + ['recovery_id' => $recoveryId]
                ];
            }
            $this->storeGuard($id, $guard);
            return ['status' => 'observed', 'revision_id' => $id, 'recovery_id' => null, 'guard' => $guard];
        });
    }

    private function pinnedGuard(array $guard, int $storeId): ?array
    {
        if (isset($guard['budgets'])) {
            return $guard;
        }
        foreach ($this->history->recent($storeId) as $baseline) {
            if (($baseline['id'] ?? null) === $guard['baseline'] && ($baseline['origin'] ?? null) === $guard['origin']
                && ($baseline['path'] ?? null) === $guard['path'] && ($baseline['device'] ?? null) === $guard['device']
                && ($baseline['metrics'] ?? null) === $guard['metrics']) {
                // Earlier failures may have used changing budgets. Retain the timestamp to reject duplicates.
                try {
                    $pinned = $this->guard->begin($baseline, $storeId, $guard['limit'], $guard['started']);
                } catch (LocalizedException) {
                    return null;
                }
                $pinned['last'] = $guard['last'];
                return $pinned;
            }
        }
        return null;
    }

    private function undo(int $storeId, array $item, int $actor, array $state, ?array $guard = null): int
    {
        if (!$this->matchesRevision($item['fingerprint'], $state)) {
            throw new LocalizedException(__('Delivery settings changed. Reload this view before applying or restoring a revision.'));
        }
        $updates = [];
        foreach ($item['snapshot'] as $path => $change) {
            $updates[$path] = $change['override'];
        }
        return $this->write($storeId, $actor, $state, ($guard ? 'automatic recovery ' : 'undo ') . $item['revision_id'], $updates, $guard);
    }

    private function write(int $storeId, int $actor, array $state, string $operation, array $updates, ?array $guard = null): int
    {
        $code = $this->stores->getStore($storeId)->getCode();
        $previous = [];
        foreach ($updates as $path => $value) {
            if (!in_array($path, Profiles::MANAGED, true)) {
                throw new LocalizedException(__('This setting cannot be restored by a profile.'));
            }
            $current = $state['overrides'][$path] ?? null;
            if ($value === $current || ($current === null && $value === $state['values'][$path])) {
                continue;
            }
            if ($this->checker->isReadOnly(Config::SECTION . '/' . $path, 'stores', $code)) {
                throw new LocalizedException(__('Deployment configuration locks %1. No changes were made.', $path));
            }
            $previous[$path] = ['override' => $current, 'from' => $state['values'][$path], 'to' => $value];
        }
        if (!$previous) {
            throw new LocalizedException(__('The store already uses these settings.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $db->beginTransaction();
        try {
            if ($this->overrides($storeId, true) !== $state['overrides']) {
                throw new LocalizedException(__('A setting changed during this update. Reload the workspace.'));
            }
            foreach ($previous as $path => $change) {
                $key = Config::SECTION . '/' . $path;
                if ($change['to'] === null) {
                    $this->writer->delete($key, 'stores', $storeId);
                } else {
                    $this->writer->save($key, $change['to'], 'stores', $storeId);
                }
            }
            $raw = $this->overrides($storeId);
            $effective = $state['values'];
            foreach ($previous as $path => $change) {
                $effective[$path] = $change['to'] ?? trim((string)$this->scope->getValue(
                    Config::SECTION . '/' . $path, 'website', $this->stores->getStore($storeId)->getWebsiteId()
                ));
            }
            $db->insert($table, [
                'store_id' => $storeId, 'admin_id' => $actor, 'operation' => $operation,
                'snapshot' => json_encode($previous, JSON_THROW_ON_ERROR),
                'fingerprint' => $this->digest($raw, $effective),
                'guard' => $guard ? json_encode($guard, JSON_THROW_ON_ERROR) : null
            ]);
            $id = (int)$db->lastInsertId($table);
            if (isset($guard['recovered_from'])) {
                $this->storeGuard($guard['recovered_from'], $guard + ['recovery_id' => $id]);
            }
            $cutoff = $db->fetchOne($db->select()->from($table, 'revision_id')->where('store_id = ?', $storeId)
                ->order('revision_id DESC')->limit(1, 50));
            if ($cutoff) {
                $db->delete($table, ['store_id = ?' => $storeId, 'revision_id <= ?' => (int)$cutoff]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        $this->cache->cleanType('config');
        $this->scope->reinit();
        $this->cache->cleanType('full_page');
        return $id;
    }

    private function storeGuard(int $id, array $guard): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['guard' => json_encode($guard, JSON_THROW_ON_ERROR)],
            ['revision_id = ?' => $id]
        );
    }

    private function overrides(int $storeId, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()->from($this->resource->getTableName('core_config_data'), ['path', 'value'])
            ->where('scope = ?', 'stores')->where('scope_id = ?', $storeId)
            ->where('path IN (?)', array_map(static fn($field) => Config::SECTION . '/' . $field, Profiles::MANAGED))
            ->order('path')->forUpdate($lock);
        $result = [];
        foreach ($db->fetchPairs($select) as $path => $value) {
            $result[substr($path, strlen(Config::SECTION) + 1)] = (string)$value;
        }
        return $result;
    }

    private function digest(array $raw, array $effective): string
    {
        return hash('sha256', json_encode([$raw, $effective], JSON_THROW_ON_ERROR));
    }

    private function check(string $token, array $state): void
    {
        if (!hash_equals($state['token'], $token)) {
            throw new LocalizedException(__('Delivery settings changed. Reload this view before applying or restoring a revision.'));
        }
    }

    private function locked(int $storeId, callable $action): mixed
    {
        $key = 'kramkit_speed_release_' . $storeId;
        if ($storeId < 1 || !$this->locks->lock($key, 0)) {
            throw new LocalizedException(__('This store view is busy. Retry when the other revision finishes.'));
        }
        try {
            $this->scope->reinit();
            return $action();
        } finally {
            $this->locks->unlock($key);
        }
    }
}
