<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Asset;

use UnexpectedValueException;

/** Add a descriptor to complete font-face rules while preserving the original CSS bytes. */
final class FontDisplay
{
    private const FONT_FACE = '@font-face';
    private const GROUPS = ['@media', '@supports', '@layer', '@container', '@scope'];
    private const COMPONENTS = ['(' => ')', '[' => ']'];
    private const TOKEN = <<<'REGEX'
~\G(?:
    (?<trivia>[ \t\r\n\f]++|/\*.*?\*/)
    | url\([ \t\r\n\f]*
        (?:
            "(?:[^"\\\r\n\f]++|\\(?:\r\n|.))*+"
            | '(?:[^'\\\r\n\f]++|\\(?:\r\n|.))*+'
            | (?:[^"'()\\\x00-\x20\x7f]++|\\(?:[0-9a-f]{1,6}(?:\r\n|[ \t\r\n\f])?|[^\r\n\f]))*+
        )
        [ \t\r\n\f]*\)
    | "(?:[^"\\\r\n\f]++|\\(?:\r\n|.))*+"
    | '(?:[^'\\\r\n\f]++|\\(?:\r\n|.))*+'
    | @[a-z_-][a-z0-9_-]*+(?![\x80-\xff\\])
    | \\(?:[0-9a-f]{1,6}(?:\r\n|[ \t\r\n\f])?|[^\r\n\f])
    | [()\[\]{}:;]
    | [^ \t\r\n\f"'\\/()\[\]{}:;@]++ | /(?!\*) | @
)~isx
REGEX;

    public function apply(string $css, string $strategy): string
    {
        $positions = [];
        $offset = 0;
        $rules = [];
        $start = null;
        while (($token = $this->next($css, $offset)) !== null) {
            if ($start === self::FONT_FACE) {
                if ($token !== '{' || ($rules !== [] && !end($rules))) {
                    throw $this->unsupported();
                }
                $position = $offset;
                if (!$this->hasDisplayDescriptor($css, $offset)) {
                    $positions[] = $position;
                }
                $start = null;
                continue;
            }

            if ($token === '{') {
                $rules[] = ($rules === [] || end($rules)) && in_array($start, self::GROUPS, true);
                $start = null;
            } elseif ($token === '}') {
                if ($rules === []) {
                    throw $this->unsupported();
                }
                array_pop($rules);
                $start = null;
            } elseif ($token === ';') {
                $start = null;
            } else {
                $keyword = strtolower($token);
                if (($keyword === self::FONT_FACE && $start !== null) || in_array($token, self::COMPONENTS, true)) {
                    throw $this->unsupported();
                }
                $start ??= $keyword;
                $this->skipComponent($css, $offset, $token);
            }
        }
        if ($rules !== [] || $start === self::FONT_FACE) {
            throw $this->unsupported();
        }
        if ($positions === []) {
            return $css;
        }

        $cursor = 0;
        $result = '';
        foreach ($positions as $position) {
            $result .= substr($css, $cursor, $position - $cursor) . 'font-display:' . $strategy . ';';
            $cursor = $position;
        }
        return $result . substr($css, $cursor);
    }

    private function hasDisplayDescriptor(string $css, int &$offset): bool
    {
        $descriptor = null;
        $value = false;
        $hasDisplay = false;
        while (($token = $this->next($css, $offset)) !== null) {
            if ($token === '}' || $token === ';') {
                if ($descriptor !== null && !$value) {
                    throw $this->unsupported();
                }
                if ($token === '}') {
                    return $hasDisplay;
                }
                $descriptor = null;
                $value = false;
            } elseif ($value) {
                if ($token === '{' || in_array($token, self::COMPONENTS, true)) {
                    throw $this->unsupported();
                }
                $this->skipComponent($css, $offset, $token);
            } elseif ($descriptor === null && preg_match('/\A[a-z_-][a-z0-9_-]*\z/i', $token)) {
                $descriptor = strtolower($token);
            } elseif ($descriptor !== null && $token === ':') {
                $hasDisplay = $hasDisplay || $descriptor === 'font-display';
                $value = true;
            } else {
                throw $this->unsupported();
            }
        }
        throw $this->unsupported();
    }

    private function skipComponent(string $css, int &$offset, string $opening): void
    {
        if (!isset(self::COMPONENTS[$opening])) {
            return;
        }
        $closers = [self::COMPONENTS[$opening]];
        while (($token = $this->next($css, $offset)) !== null) {
            if (isset(self::COMPONENTS[$token])) {
                $closers[] = self::COMPONENTS[$token];
            } elseif (in_array($token, self::COMPONENTS, true)) {
                if (array_pop($closers) !== $token) {
                    throw $this->unsupported();
                }
                if ($closers === []) {
                    return;
                }
            }
        }
        throw $this->unsupported();
    }

    private function next(string $css, int &$offset): ?string
    {
        while ($offset < strlen($css)) {
            if (preg_match(self::TOKEN, $css, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                throw $this->unsupported();
            }
            $offset += strlen($match[0]);
            if (strcasecmp($match[0], 'url') === 0 && ($css[$offset] ?? '') === '(') {
                throw $this->unsupported();
            }
            if ($match['trivia'] === null) {
                return $match[0];
            }
        }
        return null;
    }

    private function unsupported(): UnexpectedValueException
    {
        return new UnexpectedValueException('The stylesheet contains unsupported or ambiguous font-face syntax.');
    }
}
