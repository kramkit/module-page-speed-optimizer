<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

/**
 * Iterate source spans without reserializing merchant markup. Raw text, foreign
 * content and templates are opaque. An ambiguous boundary aborts the whole pass.
 */
final class Scanner
{
    private const RAW = [
        'script' => true, 'style' => true, 'title' => true, 'textarea' => true, 'noscript' => true,
        'iframe' => true, 'xmp' => true, 'noembed' => true, 'noframes' => true
    ];
    private const PROTECTED = [
        'template' => true, 'pre' => true, 'code' => true, 'svg' => true, 'math' => true, 'object' => true
    ];
    private const TAG = '~<(?:[!?]|(/?)([a-zA-Z][^\s/>]*))~';
    private const ATTRIBUTE = <<<'REGEX'
~\G\s+([^\s"'=<>\x60/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>\x60]+)))?~
REGEX;

    /**
     * A name filter skips token creation while applying the same boundary checks to all markup.
     *
     * @return \Generator<int, array{name:string, closing:bool, start:int, length:int, raw:string,
     *     attrs:array, duplicate:bool, srcSpan:array{int, int}|null}>
     */
    public function tokens(string $html, ?string $only = null): \Generator
    {
        $offset = 0;
        $depth = [];
        $outer = null;
        while (preg_match(self::TAG, $html, $parts, PREG_OFFSET_CAPTURE, $offset)) {
            $start = $parts[0][1];
            if (!isset($parts[2])) {
                if (substr_compare($html, '<!--', $start, 4) === 0) {
                    $end = strpos($html, '-->', $start + 4);
                    if ($end === false) {
                        throw new \UnexpectedValueException('Unclosed HTML comment.');
                    }
                    $offset = $end + 3;
                    continue;
                }
                $end = strpos($html, '>', $start + 2);
                if ($end === false) {
                    throw new \UnexpectedValueException('Unclosed HTML declaration.');
                }
                $offset = $end + 1;
                continue;
            }
            $name = strtolower($parts[2][0]);
            $closing = $parts[1][0] === '/';
            $offset = $start + strlen($parts[0][0]);
            $collect = !$depth && ($only === null || $name === $only);
            $attrs = [];
            $duplicate = false;
            $srcSpan = null;
            while (($html[$offset] ?? '') !== '>' && preg_match(self::ATTRIBUTE, $html, $attr, 0, $offset)) {
                $length = strlen($attr[0]);
                if ($collect) {
                    $key = strtolower($attr[1]);
                    if ($key === 'src') {
                        $srcSpan = [$offset - $start, $length];
                    }
                    $duplicate = $duplicate || isset($attrs[$key]);
                    // preg_match omits trailing unmatched groups, so read the value captures in reverse.
                    $value = $attr[4] ?? $attr[3] ?? $attr[2] ?? '';
                    $attrs[$key] = str_contains($value, '&')
                        ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value;
                }
                $offset += $length;
            }
            $selfClosing = false;
            if (($html[$offset] ?? '') === '>') {
                $offset++;
            } elseif (preg_match('~\G\s*(/?)>~', $html, $tail, 0, $offset)) {
                $selfClosing = $tail[1] === '/';
                $offset += strlen($tail[0]);
            } else {
                throw new \UnexpectedValueException('Ambiguous HTML attributes.');
            }
            $token = $collect ? [
                'name' => $name, 'closing' => $closing, 'start' => $start,
                'attrs' => $attrs, 'duplicate' => $duplicate, 'srcSpan' => $srcSpan
            ] : null;
            if (!$closing && isset(self::RAW[$name])) {
                if (!preg_match('~</' . $name . '\s*>~i', $html, $end, PREG_OFFSET_CAPTURE, $offset)) {
                    throw new \UnexpectedValueException('Unclosed raw text element.');
                }
                $offset = $end[0][1] + strlen($end[0][0]);
            } elseif (isset(self::PROTECTED[$name])) {
                if (!$closing && !($selfClosing && ($name === 'svg' || $name === 'math'))) {
                    if (!$depth) {
                        $outer = $token;
                    }
                    $depth[] = $name;
                } elseif ($closing && $depth && end($depth) === $name) {
                    array_pop($depth);
                    if (!$depth) {
                        $token = $outer;
                    }
                }
            } elseif ($name === 'plaintext') {
                throw new \UnexpectedValueException('Plain text document.');
            }
            if (!$depth && $token !== null) {
                $start = $token['start'];
                $token['length'] = $offset - $start;
                $token['raw'] = substr($html, $start, $token['length']);
                yield $token;
            }
        }
        if ($depth) {
            throw new \UnexpectedValueException('Unclosed protected HTML element.');
        }
    }
}
