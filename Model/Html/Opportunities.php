<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

/** Rejection only. A possible match must still pass the full HTML scanner before any edit. */
final class Opportunities
{
    public const PASS = 0;
    public const SAFE = 1;
    public const BALANCED = 2;
    public const AGGRESSIVE = 3;

    public static function possible(Scanner $scanner, string $html, string $name, array $ignore): bool
    {
        $offset = $count = 0;
        $prefix = '<' . $name;
        while (($start = stripos($html, $prefix, $offset)) !== false) {
            $offset = $start + strlen($prefix);
            if (++$count > 64) {
                return true;
            }
            $end = strpos($html, '>', $offset);
            if ($end === false || $end - $start > 8192) {
                return true;
            }
            $tag = substr($html, $start, $end + 1 - $start);
            try {
                // A quoted angle bracket or other ambiguity falls back to normal processing.
                $token = $scanner->tokens($name === 'iframe' ? $tag . '</iframe>' : $tag)->current();
            } catch (\UnexpectedValueException) {
                return true;
            }
            if (!$token || $token['name'] !== $name) {
                return true;
            }
            $attrs = $token['attrs'];
            if ($token['duplicate'] || isset($attrs['data-kk-skip'])) {
                continue;
            }
            if ($name === 'link') {
                if (strcasecmp($attrs['media'] ?? '', 'print') === 0) {
                    return true;
                }
            } elseif (Markup::candidate($attrs, $ignore)) {
                return true;
            }
        }
        return false;
    }

    public static function video(Scanner $scanner, string $html): bool
    {
        if (stripos($html, '<video') === false) {
            return false;
        }
        foreach ($scanner->tokens($html, 'video') as $token) {
            if (!$token['closing'] && !$token['duplicate'] && !isset($token['attrs']['data-kk-skip'])
                && !isset($token['attrs']['preload']) && !isset($token['attrs']['autoplay'])) {
                return true;
            }
        }
        return false;
    }
}
