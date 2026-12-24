<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Release;

use Magento\Framework\Exception\LocalizedException;

class Guard
{
    private const METRICS = ['lcp_ms', 'cls', 'tbt_ms', 'score'];

    public function begin(array $report, int $storeId, float $limit, int $now): array
    {
        if (!is_string($report['id'] ?? null) || $report['id'] === ''
            || !is_string($report['origin'] ?? null) || $report['origin'] === ''
            || !is_string($report['path'] ?? null) || !in_array($report['device'] ?? null, ['mobile', 'desktop'], true)
            || ($report['store_id'] ?? null) !== $storeId
            || ($report['passed'] ?? null) !== true || !$this->recent($report, $now)
            || !$this->validMetrics($report['metrics'] ?? null) || !$this->validMetrics($report['budgets'] ?? null)) {
            throw new LocalizedException(__('Choose a passing baseline measured and imported in the last 24 hours for this view.'));
        }
        return [
            'store_id' => $storeId, 'origin' => $report['origin'], 'baseline' => $report['id'], 'path' => $report['path'],
            'device' => $report['device'], 'metrics' => $report['metrics'], 'budgets' => $report['budgets'],
            'limit' => is_finite($limit) ? max(0, min(100, $limit)) : 10,
            'started' => $now, 'expires' => $now + 86400, 'status' => 'active',
            'misses' => 0, 'last' => null, 'failed' => [], 'repeated' => [], 'comparison' => null
        ];
    }

    /** Compare every run with the pinned baseline, even after an intermediate failure. */
    public function evaluate(array $guard, array $report, int $now): array
    {
        $time = $this->capturedAt($report);
        $measurement = $report['measured_at'] ?? null;
        $reportId = $report['id'] ?? null;
        if (($guard['status'] ?? 'active') !== 'active' || !$this->validMetrics($guard['budgets'] ?? null)
            || $guard['origin'] !== ($report['origin'] ?? null) || $guard['store_id'] !== ($report['store_id'] ?? null)
            || $guard['path'] !== ($report['path'] ?? null) || $guard['device'] !== ($report['device'] ?? null)
            || $guard['expires'] <= $now || !$this->validMetrics($report['metrics'] ?? null)
            || $time === false || $time < $guard['started'] || $time > $now
            || !is_int($measurement) || $measurement <= $guard['started'] || $measurement > $time + 60
            || $measurement >= $guard['expires'] || $measurement <= ($guard['last'] ?? 0)
            || !is_string($reportId) || $reportId === '' || $guard['baseline'] === $reportId
            || ($guard['comparison']['report_id'] ?? null) === $reportId) {
            return $guard;
        }
        $failed = [];
        $metrics = [];
        foreach (self::METRICS as $name) {
            $baseline = $guard['metrics'][$name];
            $value = $report['metrics'][$name];
            $budget = $guard['budgets'][$name];
            $worse = $name === 'score' ? $baseline - $value : $value - $baseline;
            $exceeded = $name === 'score' ? $value < $budget : $value > $budget;
            $overLimit = $baseline > 0 && $worse > $baseline * ($guard['limit'] / 100);
            if ($worse > 0 && ($exceeded || $overLimit)) {
                $failed[] = $name;
            }
            $percent = $baseline > 0 ? max(0, $worse) / $baseline * 100 : null;
            $metrics[$name] = [
                'baseline' => $baseline, 'value' => $value, 'budget' => $budget,
                'regression_percent' => $percent !== null && is_finite($percent) ? round($percent, 2) : null,
                'outside_budget' => $exceeded, 'over_limit' => $overLimit
            ];
        }
        $repeated = array_values(array_intersect($failed, $guard['failed']));
        $guard['misses'] = !$failed ? 0 : ($repeated ? 2 : 1);
        $guard['last'] = $measurement;
        $guard['failed'] = $failed;
        $guard['repeated'] = $repeated;
        $guard['comparison'] = ['report_id' => $reportId, 'measured_at' => $measurement, 'metrics' => $metrics];
        return $guard;
    }

    public function recent(array $report, int $now): bool
    {
        $created = $this->capturedAt($report);
        $measured = $report['measured_at'] ?? null;
        return $created !== false && $created <= $now && $created >= $now - 86400
            && is_int($measured) && $measured >= $now - 86400 && $measured <= $now && $measured <= $created + 60;
    }

    private function capturedAt(array $report): int|false
    {
        return is_string($report['captured_at'] ?? null) ? strtotime($report['captured_at']) : false;
    }

    private function validMetrics(mixed $metrics): bool
    {
        if (!is_array($metrics)) {
            return false;
        }
        foreach (self::METRICS as $name) {
            $value = $metrics[$name] ?? null;
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0
                || ($name === 'score' && $value > 100)) {
                return false;
            }
        }
        return true;
    }
}
