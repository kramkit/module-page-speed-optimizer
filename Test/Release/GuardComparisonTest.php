<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Release;

use KramKit\PageSpeedOptimizer\Model\Release\Guard;
use PHPUnit\Framework\TestCase;

class GuardComparisonTest extends TestCase
{
    private const START = 1700000000;

    public function testMeasurementsUsePinnedBudgetsAndScoreDirection(): void
    {
        $guard = new Guard();
        $watch = $guard->begin($this->report(0), 2, 10, self::START);
        $report = $this->report(1);
        $report['budgets'] = ['score' => 80, 'lcp_ms' => 2000, 'cls' => 0.01, 'tbt_ms' => 25];
        $report['metrics'] = ['score' => 89, 'lcp_ms' => 1490, 'cls' => 0.01, 'tbt_ms' => 100];
        $watch = $guard->evaluate($watch, $report, self::START + 1);
        self::assertSame(['score'], $watch['failed']);
        self::assertSame([], $watch['repeated']);
        self::assertSame('report1', $watch['comparison']['report_id']);
        $metrics = $watch['comparison']['metrics'];
        self::assertSame([
            'baseline' => 94, 'value' => 89, 'budget' => 90,
            'regression_percent' => 5.32, 'outside_budget' => true, 'over_limit' => false
        ], $metrics['score']);
        self::assertFalse($metrics['cls']['outside_budget']);
        self::assertFalse($metrics['tbt_ms']['outside_budget']);
        self::assertNull($metrics['tbt_ms']['regression_percent']);

        $report = $this->report(2);
        $report['metrics']['tbt_ms'] = 250;
        $report['metrics']['score'] = 88;
        $watch = $guard->evaluate($watch, $report, self::START + 2);
        self::assertSame(2, $watch['misses']);
        self::assertSame(['tbt_ms', 'score'], $watch['failed']);
        self::assertSame(['score'], $watch['repeated']);
    }

    public function testReportsWithInvalidMetricsOrReplayedMeasurementsHaveNoEffect(): void
    {
        $guard = new Guard();
        $original = $guard->begin($this->report(0), 2, 10, self::START);
        $accepted = $guard->evaluate($original, $this->report(1), self::START + 1);
        $later = $this->report(2);
        foreach ([
            ['captured_at' => 'invalid'], ['measured_at' => self::START + 100],
            ['measured_at' => self::START + 1], ['id' => 'report1'], ['metrics' => ['score' => 100]]
        ] as $invalid) {
            self::assertSame($accepted, $guard->evaluate($accepted, $invalid + $later, self::START + 100));
        }
        self::assertSame($accepted, $guard->evaluate($accepted, $this->report(3), self::START + 86400));
    }

    private function report(int $offset): array
    {
        return [
            'id' => 'report' . $offset, 'store_id' => 2, 'origin' => 'example', 'device' => 'mobile',
            'path' => '/', 'passed' => true, 'captured_at' => gmdate('c', self::START + $offset),
            'measured_at' => self::START + $offset,
            'metrics' => ['score' => 94, 'lcp_ms' => 1450, 'cls' => 0.02, 'tbt_ms' => 0],
            'budgets' => ['score' => 90, 'lcp_ms' => 1500, 'cls' => 0.1, 'tbt_ms' => 200]
        ];
    }
}
