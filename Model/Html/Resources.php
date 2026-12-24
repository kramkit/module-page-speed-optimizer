<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Config\Rules;

class Resources
{
    public function __construct(private readonly Config $config)
    {
    }

    public function plan(int $store): array
    {
        $result = ['defer' => [], 'async' => [], 'footer' => [], 'delay' => [], 'hints' => []];
        foreach (['defer', 'async', 'footer', 'delay', 'preconnect', 'preload'] as $key) {
            $input = $this->config->value('assets/' . $key, $store);
            if ($input === '' || !Rules::valid('assets/' . $key, $input)) {
                continue;
            }
            $lines = $this->config->lines('assets/' . $key, $store);
            if (in_array($key, ['defer', 'async', 'footer', 'delay'], true)) {
                $result[$key] = $lines;
                continue;
            }
            foreach ($lines as $line) {
                if ($key === 'preconnect') {
                    $attrs = ['rel' => $key, 'href' => rtrim($line, '/'), 'crossorigin' => 'anonymous'];
                } else {
                    [$type, $url, $device] = array_pad(explode(' ', $line), 3, '');
                    $attrs = ['rel' => $key, 'as' => $type, 'href' => $url];
                    if ($type === 'font') {
                        $attrs['crossorigin'] = 'anonymous';
                    }
                    if ($device !== '') {
                        $attrs['media'] = $device === 'mobile' ? '(max-width: 767px)' : '(min-width: 768px)';
                    }
                }
                $result['hints'][$this->hintKey($attrs)] = Markup::add('<link>', 'link', $attrs);
            }
        }
        return $result;
    }

    public function hintKey(array $attrs): string
    {
        return strtolower($attrs['rel'] ?? '') . '|' . rtrim($attrs['href'] ?? '', '/') . '|' . ($attrs['media'] ?? '');
    }

    public function script(array $token, array $plan, array &$stats, bool $inHead, string &$footer): string
    {
        $a = $token['attrs'];
        if (!isset($a['src']) || array_intersect(['nomodule', 'async', 'defer', 'data-mage-init', 'onload'], array_keys($a))
            || !in_array(strtolower($a['type'] ?? ''), ['', 'text/javascript', 'application/javascript'], true)
            || ThirdParty::protectedScript($a['src'])) {
            return $token['raw'];
        }
        $url = explode('?', $a['src'], 2)[0];
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || !preg_match('~^(?:https?://[^/]+)?/(?!/)~i', $url)
            || !preg_match('~^<script\b[^>]*>\s*</script\s*>$~iD', $token['raw'])) {
            return $token['raw'];
        }
        foreach (['defer', 'async', 'footer', 'delay'] as $strategy) {
            if (in_array($url, $plan[$strategy], true) || in_array($path, $plan[$strategy], true)) {
                if ($strategy === 'delay') {
                    $candidate = ThirdParty::delay($a, $token['raw']);
                    $stats['delayed'] += (int)($candidate !== $token['raw']);
                    return $candidate;
                }
                if ($strategy === 'footer') {
                    if (!$inHead || array_diff(array_keys($a), ['src', 'type', 'integrity', 'crossorigin', 'nonce'])) {
                        return $token['raw'];
                    }
                    $footer .= $token['raw'];
                    $stats['footer']++;
                    return '';
                }
                $stats[$strategy]++;
                return Markup::add($token['raw'], 'script', [$strategy => true]);
            }
        }
        return $token['raw'];
    }
}
