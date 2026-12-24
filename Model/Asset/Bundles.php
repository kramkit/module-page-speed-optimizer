<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Asset;

use KramKit\PageSpeedOptimizer\Model\Html\Scanner;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

final class Bundles
{
    private const SPACE = " \t\r\n\f";
    private const HEAD_CONTENT = ['base', 'link', 'meta', 'noscript', 'script', 'style', 'template', 'title'];
    private const SCRIPT_ATTRIBUTES = ['src', 'type', 'defer'];
    private const STYLE_ATTRIBUTES = ['href', 'rel', 'type', 'media'];

    public function __construct(
        private readonly Manifest $manifest,
        private readonly Storage $storage,
        private readonly Scanner $scanner,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function rewrite(string $html, string $action, int $storeId): string
    {
        try {
            $json = $this->storage->readBuiltPlan();
            if ($json === null) {
                return $html;
            }
            $plan = $this->manifest->decode($json, true);
            $bundles = $plan['routes'][$storeId . ':' . $action] ?? [];
            if ($bundles === [] || $plan['deployment'] !== $this->storage->deployment()) {
                return $html;
            }
            $store = $this->stores->getStore($storeId);
            if (!$store instanceof Store) {
                return $html;
            }
            $base = $store->getBaseUrl(UrlInterface::URL_TYPE_STATIC);
            if (!preg_match('~\Ahttps?://[^/\s<>"\'?#@]+/[^\s<>"\'?#]*\z~i', $base)
                || !str_ends_with($base, '/')
            ) {
                return $html;
            }

            return $this->rewriteHead($html, $base, $bundles);
        } catch (\Throwable) {
            return $html;
        }
    }

    private function rewriteHead(string $html, string $base, array $bundles): string
    {
        $tokens = $this->headTokens($html);
        $candidates = [];
        foreach ($tokens as $token) {
            $candidates[] = $this->candidate($token, $base);
        }

        $edits = [];
        foreach ($candidates as $index => $candidate) {
            if ($candidate === null || !isset($bundles[$candidate['path']])) {
                continue;
            }

            $bundle = $bundles[$candidate['path']];
            if ($bundle['type'] !== $candidate['type']) {
                continue;
            }
            $end = $this->matchingEnd($html, $tokens, $candidates, $index, $candidate, $bundle['assets']);
            if ($end === null || !$this->storage->isPublished($bundle['output'])) {
                continue;
            }
            $start = $tokens[$index]['start'];
            $edits[] = [$start, $end - $start, $this->render($candidate, $base . $bundle['output'])];
        }
        foreach (array_reverse($edits) as [$start, $length, $replacement]) {
            $html = substr_replace($html, $replacement, $start, $length);
        }
        return $html;
    }

    private function headTokens(string $html): array
    {
        $cursor = 0;
        $opening = ['head', 'html'];
        $head = [];
        foreach ($this->scanner->tokens($html) as $token) {
            $gap = substr($html, $cursor, $token['start'] - $cursor);
            if (!$this->isHeadGap($gap, $cursor === 0)) {
                return [];
            }
            $cursor = $token['start'] + $token['length'];
            if ($opening !== []) {
                if ($token['closing'] || $token['name'] !== array_pop($opening)) {
                    return [];
                }
                continue;
            }
            if ($token['name'] === 'head' && $token['closing']) {
                return $head;
            }
            if ($token['closing'] || !in_array($token['name'], self::HEAD_CONTENT, true)
                || ($token['name'] === 'script' && str_contains($token['raw'], '<!--')
                    && preg_match('~<script[ \t\r\n\f/>]~i', substr($token['raw'], 1)))
            ) {
                return [];
            }
            $head[] = $token;
        }
        return [];
    }

    private function isHeadGap(string $gap, bool $beforeHtml): bool
    {
        if (str_contains($gap, '--!>') || str_contains($gap, '<!-->') || str_contains($gap, '<!--->')) {
            return false;
        }
        $doctype = $beforeHtml ? '|<!doctype[ \t\r\n\f]+html[ \t\r\n\f]*>' : '';
        return (bool) preg_match('~\A(?:[ \t\r\n\f]++|<!--(?s:.*?)-->' . $doctype . ')*+\z~i', $gap);
    }

    private function candidate(array $token, string $base): ?array
    {
        if ($token['duplicate']) {
            return null;
        }
        $attrs = $token['attrs'];
        if ($token['name'] === 'script') {
            if (array_diff(array_keys($attrs), self::SCRIPT_ATTRIBUTES) !== []
                || (isset($attrs['type']) && strcasecmp($attrs['type'], 'text/javascript') !== 0)
                || (isset($attrs['defer']) && !in_array(strtolower($attrs['defer']), ['', 'defer'], true))
                || !preg_match('~\A<script[ \t\r\n\f][^<>]*(?<!/)>[ \t\r\n\f]*</script[ \t\r\n\f]*>\z~i',
                    $token['raw'])
            ) {
                return null;
            }
            $type = 'js';
            $url = $attrs['src'] ?? '';
            unset($attrs['src']);
        } elseif ($token['name'] === 'link') {
            if (array_diff(array_keys($attrs), self::STYLE_ATTRIBUTES) !== []
                || strcasecmp($attrs['rel'] ?? '', 'stylesheet') !== 0
                || (isset($attrs['type']) && strcasecmp($attrs['type'], 'text/css') !== 0)
                || (isset($attrs['media']) && !in_array(strtolower($attrs['media']), ['all', 'screen', 'print'], true))
            ) {
                return null;
            }
            $type = 'css';
            $url = $attrs['href'] ?? '';
            unset($attrs['href']);
        } else {
            return null;
        }

        if (!str_starts_with($url, $base)) {
            return null;
        }
        ksort($attrs);
        return ['type' => $type, 'path' => substr($url, strlen($base)), 'attrs' => $attrs];
    }

    private function matchingEnd(
        string $html,
        array $tokens,
        array $candidates,
        int $index,
        array $candidate,
        array $assets
    ): ?int {
        $end = $tokens[$index]['start'] + $tokens[$index]['length'];
        foreach (array_slice($assets, 1) as $asset) {
            $index++;
            $expected = $candidate;
            $expected['path'] = $asset;
            if (($candidates[$index] ?? null) !== $expected) {
                return null;
            }
            $gap = $tokens[$index]['start'] - $end;
            if (strspn($html, self::SPACE, $end, $gap) !== $gap) {
                return null;
            }
            $end = $tokens[$index]['start'] + $tokens[$index]['length'];
        }
        return $end;
    }

    private function render(array $candidate, string $url): string
    {
        $script = $candidate['type'] === 'js';
        $name = $script ? 'script' : 'link';
        $urlAttr = $script ? 'src' : 'href';
        $html = '<' . $name . ' ' . $urlAttr . '="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"';
        foreach ($candidate['attrs'] as $attr => $value) {
            $html .= ' ' . $attr;
            if ($attr !== 'defer') {
                $html .= '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
            }
        }
        return $html . ($script ? '></script>' : '>');
    }
}
