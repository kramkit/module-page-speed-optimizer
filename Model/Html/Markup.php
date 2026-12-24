<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

final class Markup
{
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** Insert after the element name. Attribute values and tag endings remain verbatim. */
    public static function add(string $raw, string $name, array $attributes): string
    {
        $insert = '';
        foreach ($attributes as $key => $value) {
            $insert .= ' ' . $key . ($value === true ? '' : '="' . self::escape((string)$value) . '"');
        }
        return $insert === '' ? $raw : substr_replace($raw, $insert, strlen($name) + 1, 0);
    }

    public static function candidate(array $attrs, array $ignore): bool
    {
        $url = trim($attrs['src'] ?? '');
        if ($url === '' || preg_match('~^(?!https?://)[a-z][a-z0-9+.-]*:|[{}]|<%~i', $url)
            || array_key_exists('data-src', $attrs) || array_key_exists('data-srcset', $attrs)
            || array_key_exists('data-original', $attrs) || array_key_exists('data-lazy', $attrs)
            || array_key_exists('x-bind:src', $attrs) || array_key_exists(':src', $attrs)) {
            return false;
        }
        if (!$ignore) {
            return true;
        }
        $text = $url . ' ' . ($attrs['class'] ?? '') . ' ' . ($attrs['id'] ?? '');
        foreach ($ignore as $fragment) {
            if (stripos($text, $fragment) !== false) {
                return false;
            }
        }
        return true;
    }
}
