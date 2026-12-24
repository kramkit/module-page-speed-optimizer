<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Vitals;

use KramKit\PageSpeedOptimizer\Model\Config;

final class Report
{
    public const WINDOWS = [7, 30, 90];
    public const ALERT_MINIMUM = 20;
    private const ALERT_DAYS = 7;

    public function __construct(
        private readonly Metrics $metrics,
        private readonly Storage $storage,
        private readonly Config $config
    ) {
    }

    public function build(int $storeId, array $filters, ?int $now = null): array
    {
        $days = in_array($filters['days'] ?? null, self::WINDOWS, true) ? $filters['days'] : 30;
        $pageFilter = in_array($filters['page'] ?? null, Config::ACTIONS, true) ? $filters['page'] : '';
        $device = in_array($filters['device'] ?? null, Metrics::DEVICES, true) ? $filters['device'] : '';
        $browser = in_array($filters['browser'] ?? null, Metrics::BROWSERS, true) ? $filters['browser'] : '';
        $pages = $pageFilter === '' ? Config::ACTIONS : [$pageFilter];
        $recent = [];
        $previous = [];
        $totals = [];
        $trends = [];
        $byPage = [];
        $now ??= time();
        $today = $now - $now % Storage::SECONDS_PER_DAY;
        // The extra days allow a complete like-for-like comparison even in the seven-day view.
        for ($offset = max($days - 1, self::ALERT_DAYS * 2); $offset >= 0; --$offset) {
            $date = $today - $offset * Storage::SECONDS_PER_DAY;
            $daily = [];
            foreach ($pages as $page) {
                foreach ($this->storage->day($storeId, $date, $page) as $deviceKey => $browsers) {
                    if ($device !== '' && $device !== $deviceKey) {
                        continue;
                    }
                    foreach ($browsers as $browserKey => $metrics) {
                        if ($browser !== '' && $browser !== $browserKey) {
                            continue;
                        }
                        foreach ($metrics as $metric => $histogram) {
                            foreach ($histogram as $bound => $count) {
                                $daily[$metric][$bound] = ($daily[$metric][$bound] ?? 0) + $count;
                                if ($offset < $days) {
                                    $byPage[$page][$metric][$bound] = ($byPage[$page][$metric][$bound] ?? 0) + $count;
                                }
                            }
                        }
                    }
                }
            }
            if ($offset < $days) {
                $trends[gmdate('Y-m-d', $date)] = $this->summarize($daily);
                $this->merge($totals, $daily);
            }
            if ($offset > 0 && $offset <= self::ALERT_DAYS) {
                $this->merge($recent, $daily);
            } elseif ($offset > self::ALERT_DAYS && $offset <= 2 * self::ALERT_DAYS) {
                $this->merge($previous, $daily);
            }
        }

        $slowest = [];
        foreach ($byPage as $page => $histograms) {
            $stats = $this->summarize($histograms);
            if ($stats['lcp']['p75'] !== null) {
                $stats['elements'] = $histograms['lcp_element'] ?? [];
                arsort($stats['elements'], SORT_NUMERIC);
                $slowest[$page] = $stats;
            }
        }
        uasort($slowest, static fn(array $a, array $b): int => $b['lcp']['p75'] <=> $a['lcp']['p75']);

        $configured = $this->config->value('budget/regression', $storeId);
        $limit = is_numeric($configured) && is_finite((float)$configured) && (float)$configured >= 0
            ? (float)$configured : 10.0;
        $summary = $this->summarize($totals);
        $alerts = $this->alerts($summary, $this->summarize($recent), $this->summarize($previous), $limit);
        return compact('summary', 'trends', 'slowest', 'alerts', 'days', 'pageFilter', 'device', 'browser', 'limit');
    }

    private function summarize(array $histograms): array
    {
        $summary = [];
        foreach (Metrics::THRESHOLDS as $metric => $threshold) {
            $summary[$metric] = $this->metrics->percentile($histograms[$metric] ?? []);
        }
        return $summary;
    }

    private function merge(array &$target, array $source): void
    {
        foreach ($source as $metric => $histogram) {
            foreach ($histogram as $bound => $count) {
                $target[$metric][$bound] = ($target[$metric][$bound] ?? 0) + $count;
            }
        }
    }

    private function alerts(array $summary, array $recent, array $previous, float $limit): array
    {
        $alerts = [];
        foreach (Metrics::THRESHOLDS as $metric => $threshold) {
            $value = $summary[$metric];
            if ($value['count'] >= self::ALERT_MINIMUM && $value['p75'] > $threshold) {
                $alerts[$metric]['threshold'] = $value['p75'];
            }
            $current = $recent[$metric];
            $baseline = $previous[$metric];
            if ($current['count'] < self::ALERT_MINIMUM || $baseline['count'] < self::ALERT_MINIMUM
                || $current['p75'] <= $baseline['p75']) {
                continue;
            }
            $percent = $baseline['p75'] > 0 ? 100 * ($current['p75'] - $baseline['p75']) / $baseline['p75'] : null;
            if ($percent === null || $percent > $limit) {
                $alerts[$metric]['regression'] = [
                    'p75' => $current['p75'],
                    'previous' => $baseline['p75'],
                    'percent' => $percent
                ];
            }
        }
        return $alerts;
    }
}
