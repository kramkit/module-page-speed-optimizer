<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Audit;

use KramKit\PageSpeedOptimizer\Console\AuditCommand;
use KramKit\PageSpeedOptimizer\Model\Audit\History;
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Release\Revisions;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class HistoryTest extends TestCase
{
    private string $root;
    private History $history;
    private string $mobile;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/speed-history-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static fn($key, $scope, $store) =>
            $store === 2 && $key === 'kramkit_speed/budget/lcp' ? '2000' : null);
        $this->history = new History(new DirectoryList($this->root), new Config($scope));
        $this->mobile = file_get_contents(__DIR__ . '/fixtures/mobile.json');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testStoreDeviceAndPathIsolation(): void
    {
        $first = $this->history->import($this->mobile, 1);
        self::assertTrue($first['passed']);
        self::assertSame('/catalog/shoes', $first['path']);
        self::assertNull($first['regressions']['lcp_ms']);
        self::assertEquals(94, $first['metrics']['score']);
        self::assertSame([], $this->history->recent(2));
        $second = $this->history->import($this->mobile, 2);
        self::assertFalse($second['passed']);
        self::assertNull($second['regressions']['lcp_ms']);
        $desktop = $this->history->import(file_get_contents(__DIR__ . '/fixtures/desktop.json'), 1);
        self::assertSame('desktop', $desktop['device']);
        self::assertNull($desktop['regressions']['lcp_ms']);
        $other = $this->history->import(str_replace('/shoes', '/shirts', $this->mobile), 1);
        self::assertNull($other['regressions']['lcp_ms']);
        $regressed = $this->history->import(str_replace('2410', '3000', $this->mobile), 1);
        self::assertFalse($regressed['passed']);
        self::assertGreaterThan(10, $regressed['regressions']['lcp_ms']);
        $records = $this->history->recent(1);
        self::assertCount(4, $records);
        self::assertSame($regressed['id'], $records[0]['id']);
        $json = file_get_contents($this->root . '/var/kramkit-pagespeed/audits/store-1.json');
        self::assertStringNotContainsString('private@example.test', $json);
        self::assertStringNotContainsString('shop.example', $json);
    }

    public function testComparableOriginsAndMeasurementTimes(): void
    {
        $json = json_decode($this->mobile, true, 16, JSON_THROW_ON_ERROR);
        $json['lighthouseResult']['fetchTime'] = '2025-11-03T11:15:12.100Z';
        $first = $this->history->import(json_encode($json, JSON_THROW_ON_ERROR), 1);
        self::assertSame(strtotime('2025-11-03T11:15:12Z'), $first['measured_at']);
        $alternative = $this->history->import(str_replace('shop.example', 'staging.example', $this->mobile), 1);
        self::assertNull($alternative['regressions']['lcp_ms']);
        self::assertNotSame($first['origin'], $alternative['origin']);
        $same = $this->history->import(str_replace('shop.example', 'shop.example:443', $this->mobile), 1);
        self::assertSame($first['origin'], $same['origin']);
        self::assertSame(0.0, $same['regressions']['lcp_ms']);
        self::assertNull($same['measured_at']);
    }

    public function testCliGateCanFailAnOtherwiseWithinBudgetReport(): void
    {
        $this->history->import(str_replace('2410', '1200', $this->mobile), 1);
        $revisions = $this->createMock(Revisions::class);
        $revisions->expects(self::never())->method('reviewResult');
        $tester = new CommandTester(new AuditCommand($this->history, $revisions));
        $file = __DIR__ . '/fixtures/mobile.json';
        self::assertSame(1, $tester->execute(['--store' => '1', '--file' => $file, '--json' => true, '--ci' => true]));
        $record = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertFalse($record['passed']);
        self::assertArrayNotHasKey('release_review', $record);
        self::assertSame(0, $tester->execute(['--store' => '1', '--file' => $file, '--ci' => true]));
        self::assertSame(1, $tester->execute(['--store' => '0', '--file' => $file]));
    }

    public function testCliOptInReportsReleaseReviewAndCanFailWhenTheAuditPasses(): void
    {
        $revisions = $this->createMock(Revisions::class);
        $revisions->expects(self::exactly(5))->method('reviewResult')
            ->with(1, self::callback(static fn(array $record): bool => $record['passed'] && $record['path'] === '/catalog/shoes'))
            ->willReturnOnConsecutiveCalls(
                ['status' => 'rolled_back', 'revision_id' => 3, 'recovery_id' => 4, 'guard' => ['repeated' => ['score']]],
                ['status' => 'stale', 'revision_id' => 3, 'recovery_id' => null, 'guard' => null],
                ['status' => 'unavailable', 'revision_id' => 3, 'recovery_id' => null, 'guard' => null],
                ['status' => 'observed', 'revision_id' => 3, 'recovery_id' => null, 'guard' => ['failed' => ['lcp_ms']]],
                ['status' => 'inactive', 'revision_id' => null, 'recovery_id' => null, 'guard' => null]
            );
        $tester = new CommandTester(new AuditCommand($this->history, $revisions));
        $args = ['--store' => '1', '--file' => __DIR__ . '/fixtures/mobile.json', '--json' => true,
            '--ci' => true, '--review-release' => true];
        foreach (['rolled_back' => 1, 'stale' => 1, 'unavailable' => 1, 'observed' => 1, 'inactive' => 0] as $status => $exit) {
            self::assertSame($exit, $tester->execute($args));
            $record = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
            self::assertTrue($record['passed']);
            self::assertSame($status, $record['release_review']['status']);
        }
    }

    public function testCliRejectsReportsAboveTheImportLimit(): void
    {
        $file = $this->root . '/report.json';
        file_put_contents($file, str_pad($this->mobile, History::MAX_JSON_BYTES));
        $tester = new CommandTester(new AuditCommand($this->history, $this->createStub(Revisions::class)));
        $arguments = ['--store' => '1', '--file' => $file];
        self::assertSame(0, $tester->execute($arguments));
        self::assertCount(1, $this->history->recent(1));

        file_put_contents($file, ' ', FILE_APPEND);
        clearstatcache(true, $file);
        self::assertSame(1, $tester->execute($arguments));
        self::assertCount(1, $this->history->recent(1));
    }

    public function testInvalidReportsAreRejected(): void
    {
        foreach (['{}', str_replace('formFactor', 'unknown', $this->mobile),
            str_replace('https://', 'file://', $this->mobile), str_replace('0.94', '1.1', $this->mobile)] as $invalid) {
            try {
                $this->history->import($invalid, 1);
                self::fail('An invalid report was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->history->recent(1));
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->history->import($this->mobile, 0);
    }
}
