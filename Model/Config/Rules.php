<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Config;

final class Rules
{
    private const RANGE = [
        'cache/limit' => [1, 20], 'media/quality' => [50, 95], 'media/limit' => [1, 100], 'budget/lcp' => [0, 120000],
        'budget/score' => [0, 100], 'budget/tbt' => [0, 120000], 'budget/regression' => [0, 100]
    ];

    public static function valid(string $path, string $value): bool
    {
        if (strlen($value) > 8192) {
            return false;
        }
        if (isset(self::RANGE[$path])) {
            [$min, $max] = self::RANGE[$path];
            return ctype_digit($value) && (int)$value >= $min && (int)$value <= $max;
        }
        if (str_starts_with($path, 'pages/') && $path !== 'pages/exclude') {
            return (bool)preg_match('/^(?:-1|[0-9]|1[0-9]|20)$/D', $value);
        }
        $csv = array_map('trim', explode(',', $value));
        $lines = array_values(array_filter(array_map('trim', explode("\n", $value)), 'strlen'));
        return match ($path) {
            'general/mode' => in_array($value, ['off', 'preview', 'live'], true),
            'budget/cls' => preg_match('/^\d+(?:\.\d+)?$/D', $value) && (float)$value <= 10,
            'media/formats' => !array_diff($csv, ['avif', 'webp', 'original']) && count($csv) <= 3,
            'media/folders' => count($csv) <= 12 && self::all($csv, static fn($v) =>
                preg_match('~^(?:catalog/(?:product|category)|wysiwyg)(?:/[a-zA-Z0-9_-]+)*$~D', $v)),
            'media/widths' => count($csv) <= 8 && self::all($csv, static fn($v) =>
                ctype_digit($v) && (int)$v >= 64 && (int)$v <= 4096),
            'pages/exclude' => count($lines) <= 100 && self::all($lines, static fn($v) => str_starts_with($v, '/')),
            'loading/exclude' => count($lines) <= 100,
            'assets/preconnect' => count($lines) <= 4 && self::all($lines, static fn($v) =>
                preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?/?$~iD', $v)),
            'assets/preload' => count($lines) <= 8 && self::all($lines, static fn($v) =>
                preg_match('~^(?:(?:font|style|script) \S+|image \S+(?: (?:mobile|desktop))?)$~D', $v)
                && self::url(explode(' ', $v)[1])),
            'cache/paths' => $value === '' || \KramKit\PageSpeedOptimizer\Model\Cache\PublicPaths::validList($value),
            'cache/cloudflare_zone' => $value === '' || preg_match('/^[a-f0-9]{32}$/D', $value),
            'assets/async', 'assets/defer', 'assets/footer', 'assets/delay' => count($lines) <= 40 && self::all($lines, self::url(...)),
            default => in_array($value, ['0', '1'], true)
        };
    }

    public static function url(string $url): bool
    {
        return (bool)preg_match('~^(?:https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?)?/(?!/)[a-zA-Z0-9_./%+@=:,?&-]+$~D', $url)
            && !str_contains(rawurldecode($url), '..');
    }

    private static function all(array $entries, callable $validate): bool
    {
        foreach ($entries as $entry) {
            if (!$validate($entry)) {
                return false;
            }
        }
        return true;
    }
}
