<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Vitals;

use KramKit\PageSpeedOptimizer\Model\Config;

/** Integer upper bounds in milliseconds or thousandths of a CLS point. */
final class Metrics
{
    public const DEVICES = ['mobile', 'tablet', 'desktop'];
    public const BROWSERS = ['chrome', 'edge', 'firefox', 'safari', 'other'];
    public const ELEMENTS = ['image', 'text', 'other'];
    public const THRESHOLDS = ['lcp' => 2500, 'inp' => 200, 'cls' => 100, 'fcp' => 1800, 'ttfb' => 800];
    public const BUCKETS = [
        'lcp' => [0, 250, 500, 750, 1000, 1250, 1500, 1750, 2000, 2250, 2500, 2750, 3000, 3500, 4000, 4500,
            5000, 6000, 8000, 10000, 15000, 20000, 30000, 60000, 120000],
        'inp' => [0, 16, 24, 32, 48, 64, 80, 100, 125, 150, 175, 200, 225, 250, 275, 300, 350, 400, 450, 500,
            600, 800, 1000, 1500, 2000, 3000, 5000, 10000, 30000, 120000],
        'cls' => [0, 10, 25, 50, 75, 100, 125, 150, 175, 200, 225, 250, 300, 400, 500, 750, 1000, 1500, 2000,
            3000, 5000, 10000],
        'fcp' => [0, 100, 250, 500, 750, 1000, 1250, 1500, 1650, 1800, 1950, 2100, 2400, 2700, 3000, 3500, 4000,
            5000, 6000, 8000, 10000, 15000, 20000, 30000, 60000, 120000],
        'ttfb' => [0, 50, 100, 150, 200, 300, 400, 500, 600, 700, 800, 900, 1000, 1200, 1500, 1800, 2000, 2500,
            3000, 4000, 5000, 7500, 10000, 15000, 20000, 30000, 60000, 120000]
    ];

    /** The public schema has only fixed dimensions and bounded integer values. */
    public function beacon(array $fields): ?array
    {
        $page = $fields['page'] ?? null;
        $device = $fields['device'] ?? null;
        $browser = $fields['browser'] ?? null;
        if (($fields['consent'] ?? null) !== '1' || !in_array($page, Config::ACTIONS, true)
            || !in_array($device, self::DEVICES, true) || !in_array($browser, self::BROWSERS, true)) {
            return null;
        }
        $element = $fields['lcp_element'] ?? null;
        if (array_key_exists('lcp_element', $fields)
            && (!in_array($element, self::ELEMENTS, true) || !isset($fields['lcp']))) {
            return null;
        }
        $input = array_diff_key($fields, array_flip(['page', 'device', 'browser', 'consent', 'form_key', 'lcp_element']));
        if (!$input || array_diff_key($input, self::BUCKETS)) {
            return null;
        }
        $buckets = [];
        foreach ($input as $metric => $value) {
            if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]{0,5})$/D', $value)) {
                return null;
            }
            foreach (self::BUCKETS[$metric] as $bucket) {
                if ((int)$value <= $bucket) {
                    $buckets[$metric] = $bucket;
                    break;
                }
            }
            if (!isset($buckets[$metric])) {
                return null;
            }
        }
        return compact('page', 'device', 'browser', 'buckets', 'element');
    }

    /** @param array<int, int> $histogram */
    public function percentile(array $histogram): array
    {
        $total = array_sum($histogram);
        if ($total === 0) {
            return ['p75' => null, 'count' => 0];
        }
        ksort($histogram, SORT_NUMERIC);
        $rank = (int)ceil($total * 0.75);
        foreach ($histogram as $bound => $count) {
            $rank -= $count;
            if ($rank <= 0) {
                return ['p75' => (int)$bound, 'count' => $total];
            }
        }
        return ['p75' => null, 'count' => 0];
    }
}
