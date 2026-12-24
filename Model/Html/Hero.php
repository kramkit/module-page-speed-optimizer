<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

/** Rank early eligible images without looking at users, cookies or device hints. */
final class Hero
{
    public static function choose(Scanner $scanner, string $html, array $ignore, bool &$hasImage = false): ?int
    {
        $hasImage = false;
        $best = $marked = null;
        $top = -INF;
        $position = 0;
        foreach ($scanner->tokens($html, 'img') as $token) {
            if ($token['closing'] || $token['duplicate']) {
                continue;
            }
            $attrs = $token['attrs'];
            if (isset($attrs['data-kk-skip']) || !Markup::candidate($attrs, $ignore)) {
                continue;
            }
            $hasImage = true;
            if (strcasecmp($attrs['fetchpriority'] ?? '', 'high') === 0) {
                return $token['start'];
            }
            if (++$position > 12) {
                break;
            }
            if (isset($attrs['fetchpriority']) || strtolower($attrs['loading'] ?? '') === 'lazy'
                || isset($attrs['hidden']) || ($attrs['aria-hidden'] ?? '') === 'true') {
                continue;
            }
            if (isset($attrs['data-kk-hero'])) {
                $marked ??= $token['start'];
                continue;
            }
            $width = min(4096, (int)($attrs['width'] ?? 0));
            $height = min(4096, (int)($attrs['height'] ?? 0));
            if (($width && $width < 100) || ($height && $height < 72)) {
                continue;
            }
            $markers = ($attrs['class'] ?? '') . ' ' . ($attrs['id'] ?? '') . ' ' . ($attrs['src'] ?? '');
            if (preg_match('~(?:logo|avatar|sprite|badge|icon|swatch|thumb|spacer|pixel)~i', $markers)) {
                continue;
            }
            $score = min(18, $width * $height / 60000) - 2 * ($position - 1);
            $score += preg_match('~hero|banner|cover|gallery-placeholder|product-main~i', $markers) ? 20 : 0;
            if ($score > $top) {
                $top = $score;
                $best = $token['start'];
            }
        }
        return $marked ?? $best;
    }
}
