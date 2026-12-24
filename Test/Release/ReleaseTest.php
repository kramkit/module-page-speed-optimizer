<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Release;

use KramKit\PageSpeedOptimizer\Model\Release\Guard;
use KramKit\PageSpeedOptimizer\Model\Release\Profiles;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ReleaseTest extends TestCase
{
    private const START = 1700000000;

    private function report(int $offset = 0): array
    {
        return [
            'id' => 'report' . $offset, 'store_id' => 2, 'origin' => 'example', 'device' => 'mobile',
            'path' => '/product', 'passed' => true, 'captured_at' => gmdate('c', self::START + $offset),
            'measured_at' => self::START + $offset,
            'metrics' => ['score' => 98, 'lcp_ms' => 1600, 'cls' => 0.02, 'tbt_ms' => 0],
            'budgets' => ['score' => 90, 'lcp_ms' => 2500, 'cls' => 0.1, 'tbt_ms' => 200]
        ];
    }

    public function testTwoSequentialRegressionsMustAffectTheSameMetric(): void
    {
        $guard = new Guard();
        $watch = $guard->begin($this->report(), 2, 10, self::START);
        $bad = $this->report(1);
        $bad['metrics']['lcp_ms'] = 1850;
        $first = $guard->evaluate($watch, $bad, self::START + 1);
        self::assertSame(1, $first['misses']);
        self::assertSame($first, $guard->evaluate($first, $bad, self::START + 1));
        $second = $this->report(2);
        $second['metrics']['score'] = 89;
        $next = $guard->evaluate($first, $second, self::START + 2);
        self::assertSame(1, $next['misses']);
        self::assertSame(0, $guard->evaluate($next, $this->report(3), self::START + 3)['misses']);
        $second['metrics']['lcp_ms'] = 2000;
        self::assertSame(2, $guard->evaluate($first, $second, self::START + 2)['misses']);
        foreach (['origin' => 'other', 'store_id' => 1, 'path' => '/other', 'device' => 'desktop',
            'measured_at' => null, 'id' => 'report0'] as $key => $value) {
            self::assertSame($first, $guard->evaluate($first, [$key => $value] + $second, self::START + 2));
        }
        self::assertSame($first, $guard->evaluate($first, $second, self::START + 86400));
        $this->expectException(LocalizedException::class);
        $guard->begin(['measured_at' => self::START - 86401] + $this->report(), 2, 10, self::START);
    }

    public function testProfilesAreBoundedAndNeverActivateExternalServices(): void
    {
        $profiles = new Profiles();
        foreach ($profiles->presets() as $name => $values) {
            self::assertSame(Profiles::OPTIONS, array_keys($values));
            self::assertSame($values, $profiles->select($name, []));
            self::assertSame($values, $profiles->select('custom', $values));
            self::assertArrayNotHasKey('vitals/enabled', $values);
            self::assertArrayNotHasKey('cache/enabled', $values);
        }
        $this->expectException(LocalizedException::class);
        $profiles->select('custom', ['general/mode' => 'live'] + $values);
    }

    public function testRecommendationsRespondToMixedPagesWithoutOverridingSafetyChecks(): void
    {
        $profiles = new Profiles();
        $photo = ['eager' => 2, 'sample' => ['stats' => ['images' => 4, 'lazy' => 2]]];
        $text = ['eager' => 2, 'sample' => ['stats' => ['images' => 0, 'lazy' => 0]]];
        $media = ['errors' => 0, 'finished_at' => 1];
        self::assertSame('safe', $profiles->recommend([$photo], $media, null)['preset']);
        self::assertSame('balanced', $profiles->recommend([$photo, $photo], $media, null)['preset']);
        self::assertSame('adaptive', $profiles->recommend([$text, $photo], $media, null)['preset']);
        $audit = $this->report();
        $audit['metrics']['cls'] = 0.3;
        self::assertSame('safe', $profiles->recommend([$text, $photo], $media, $audit)['preset']);
        self::assertSame('safe', $profiles->recommend([$text, $photo], ['errors' => 1] + $media, null)['preset']);
        self::assertSame('0', $profiles->select('aggressive', [])['general/adaptive']);
    }
}
