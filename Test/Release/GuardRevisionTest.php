<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Release;

use KramKit\PageSpeedOptimizer\Model\Audit\History;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Release\Guard;
use KramKit\PageSpeedOptimizer\Model\Release\Profiles;
use KramKit\PageSpeedOptimizer\Model\Release\Revisions;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class GuardRevisionTest extends TestCase
{
    private const PREFIX = Config::SECTION . '/';
    private array $overrides = [];
    private array $inherited = [];
    private array $rows = [];
    private Profiles $profiles;
    private Revisions $revisions;

    protected function setUp(): void
    {
        $this->profiles = new Profiles();
        $this->inherited = array_fill_keys(Profiles::OPTIONS, '0') + ['general/mode' => 'live', 'budget/regression' => '10'];
        $this->overrides = [
            self::PREFIX . 'loading/images' => '1',
            self::PREFIX . 'loading/decode' => '0',
            self::PREFIX . 'assets/defer' => '/site.js'
        ];
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'order', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $db = $this->createStub(Mysql::class);
        $db->method('select')->willReturn($select);
        $db->method('fetchPairs')->willReturnCallback(function (): array {
            $overrides = $this->overrides;
            ksort($overrides);
            return $overrides;
        });
        $db->method('fetchAll')->willReturnCallback(fn(): array => array_slice($this->rows, -1));
        $db->method('lastInsertId')->willReturnCallback(fn(): string => (string)count($this->rows));
        $db->method('insert')->willReturnCallback(function ($table, array $row): int {
            $id = count($this->rows) + 1;
            $this->rows[$id] = ['revision_id' => $id] + $row;
            return 1;
        });
        $db->method('update')->willReturnCallback(function ($table, array $change, array $key): int {
            $id = $key['revision_id = ?'];
            $this->rows[$id] = array_replace($this->rows[$id], $change);
            return 1;
        });

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        $scope = $this->createStub(ReinitableConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(function ($path, $level) {
            $fallback = $this->inherited[substr($path, strlen(self::PREFIX))] ?? '';
            return $level === 'website' ? $fallback : ($this->overrides[$path] ?? $fallback);
        });
        $config = new Config($scope);
        $writer = $this->createStub(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function ($path, $value): void {
            $this->overrides[$path] = $value;
        });
        $writer->method('delete')->willReturnCallback(function ($path): void {
            unset($this->overrides[$path]);
        });

        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);
        $store = $this->createStub(Store::class);
        $store->method('getCode')->willReturn('test');
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $this->revisions = new Revisions(
            $resource, $config, $this->profiles, $writer, $this->createStub(SettingChecker::class),
            $locks, $stores, $scope, $this->createStub(TypeListInterface::class), new Guard(),
            new History($this->createStub(DirectoryList::class), $config)
        );
    }

    public function testMonitoredLiveProfileRestoresPriorExplicitAndInheritedValues(): void
    {
        $before = $this->revisions->state(2);
        $values = $this->profiles->presets()['balanced'] + ['general/mode' => 'live'];
        $id = $this->revisions->apply(2, 1, $before['token'], 'balanced profile', $values, $this->report('baseline'));
        $watch = json_decode($this->rows[$id]['guard'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('live', $this->revisions->state(2)['values']['general/mode']);
        self::assertSame('1', $this->revisions->state(2)['overrides']['loading/decode']);
        self::assertSame('1', $this->revisions->state(2)['overrides']['general/compact']);

        $first = $this->regression('first', $watch['started'], 1);
        $result = $this->revisions->reviewResult(2, $first);
        self::assertSame('observed', $result['status']);
        self::assertSame(['lcp_ms'], $result['guard']['failed']);
        self::assertSame('skipped', $this->revisions->reviewResult(2, $first)['status']);

        $result = $this->revisions->reviewResult(2, $this->regression('second', $watch['started'], 2));
        self::assertSame('rolled_back', $result['status']);
        self::assertSame(2, $result['recovery_id']);
        self::assertSame(['lcp_ms'], $result['guard']['repeated']);
        self::assertSame($before, $this->revisions->state(2));
        $original = json_decode($this->rows[$id]['guard'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(2, $original['recovery_id']);
        $recovery = $this->revisions->recent(2, 1)[0];
        self::assertSame('automatic recovery 1', $recovery['operation']);
        self::assertSame($id, $recovery['guard']['recovered_from']);
        self::assertSame($original['comparison'], $recovery['guard']['comparison']);
        self::assertSame('inactive', $this->revisions->reviewResult(2, $first)['status']);
    }

    public function testMonitoredLiveChangeRequiresACompleteProfile(): void
    {
        $before = $this->revisions->state(2);
        $this->expectException(LocalizedException::class);
        $this->revisions->apply(2, 1, $before['token'], 'delivery mode', ['general/mode' => 'live'], $this->report('baseline'));
    }

    public function testPreviewModeCanStillBeMonitoredAndExternalChangesBlockRecovery(): void
    {
        $this->inherited['general/mode'] = 'preview';
        $before = $this->revisions->state(2);
        $id = $this->revisions->apply(2, 1, $before['token'], 'delivery mode', ['general/mode' => 'live'], $this->report('baseline'));
        $watch = json_decode($this->rows[$id]['guard'], true, 16, JSON_THROW_ON_ERROR);
        self::assertNotSame($before['token'], $this->revisions->state(2)['token']);
        self::assertFalse($this->revisions->review(2, $this->regression('first', $watch['started'], 1)));

        $this->overrides[self::PREFIX . 'general/compact'] = '1';
        $second = $this->regression('second', $watch['started'], 2);
        self::assertSame('stale', $this->revisions->reviewResult(2, $second)['status']);
        self::assertSame('live', $this->revisions->state(2)['values']['general/mode']);
        self::assertCount(1, $this->rows);

        unset($this->overrides[self::PREFIX . 'general/compact']);
        self::assertTrue($this->revisions->review(2, $second));
        self::assertSame($before, $this->revisions->state(2));
    }

    public function testAnUnchangedPreAdaptiveRevisionCanStillBeUndone(): void
    {
        $before = $this->revisions->state(2);
        $id = $this->revisions->apply(2, 1, $before['token'], 'delivery mode', ['general/mode' => 'preview']);
        $state = $this->revisions->state(2);
        $legacyValues = $state['values'];
        unset($legacyValues['general/adaptive']);
        $legacyFingerprint = hash('sha256', json_encode([$state['overrides'], $legacyValues], JSON_THROW_ON_ERROR));
        $this->rows[$id]['fingerprint'] = $legacyFingerprint;
        self::assertNotSame($legacyFingerprint, $state['token']);
        self::assertTrue($this->revisions->matchesRevision($legacyFingerprint, $state));

        $this->inherited['general/adaptive'] = '1';
        self::assertFalse($this->revisions->matchesRevision($legacyFingerprint, $this->revisions->state(2)));
        $this->inherited['general/adaptive'] = '0';
        $this->overrides[self::PREFIX . 'general/adaptive'] = '0';
        self::assertFalse($this->revisions->matchesRevision($legacyFingerprint, $this->revisions->state(2)));
        unset($this->overrides[self::PREFIX . 'general/adaptive']);

        self::assertSame(2, $this->revisions->restore(2, 1, $state['token'], $id));
        self::assertSame($before, $this->revisions->state(2));
    }

    private function report(string $id): array
    {
        return [
            'id' => $id, 'origin' => 'example', 'store_id' => 2, 'path' => '/', 'device' => 'mobile',
            'captured_at' => gmdate('c', time() - 10), 'measured_at' => time() - 10, 'passed' => true,
            'metrics' => ['score' => 95, 'lcp_ms' => 1000, 'cls' => 0.02, 'tbt_ms' => 10],
            'budgets' => ['score' => 90, 'lcp_ms' => 2500, 'cls' => 0.1, 'tbt_ms' => 200]
        ];
    }

    private function regression(string $id, int $start, int $offset): array
    {
        $report = $this->report($id);
        $report['captured_at'] = gmdate('c', $start);
        $report['measured_at'] = $start + $offset;
        $report['metrics']['lcp_ms'] = 1200;
        return $report;
    }
}
