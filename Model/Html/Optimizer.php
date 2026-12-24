<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

use KramKit\PageSpeedOptimizer\Model\Asset\Bundles;
use KramKit\PageSpeedOptimizer\Model\Config;

class Optimizer
{
    public const MAX_BYTES = 4194304;
    private const STRUCTURAL = [
        'html', 'head', 'body', 'header', 'main', 'footer', 'section', 'aside', 'nav', 'article', 'div',
        'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'meta', 'link', 'title', 'style', 'script'
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Scanner $scanner,
        private readonly Images $images,
        private readonly Resources $resources,
        private readonly Bundles $bundles
    ) {
    }

    /** @return array{html:string, stats:array<string, int>, viewed?:list<string>} */
    public function run(string $html, string $action, int $store, string $runtime = ''): array
    {
        $start = hrtime(true);
        $eager = $this->config->eager($action, $store);
        if ($eager < 0 || strlen($html) > self::MAX_BYTES || !str_contains(strtolower(substr($html, 0, 2048)), '<html')) {
            return ['html' => $html, 'stats' => []];
        }
        $flags = [];
        foreach ([
            'general/compact', 'general/restore', 'general/adaptive', 'loading/images', 'loading/priority', 'loading/decode',
            'loading/frames', 'loading/video', 'loading/background', 'media/enabled', 'media/dimensions',
            'assets/print', 'assets/bundles', 'media/viewed', 'media/blur', 'loading/smart_priority', 'loading/embeds'
        ] as $key) {
            $flags[explode('/', $key)[1]] = $this->config->flag($key, $store);
        }
        $stats = array_fill_keys([
            'images', 'lazy', 'priority', 'decoding', 'frames', 'video', 'pictures', 'dimensions', 'fallbacks',
            'defer', 'async', 'footer', 'print', 'hints', 'compact', 'bundled', 'runtime', 'missing_size', 'delayed', 'embeds', 'blocking', 'styles', 'scripts'
        ], 0);
        $stats['before'] = strlen($html);
        if ($flags['bundles']) {
            $updated = $this->bundles->rewrite($html, $action, $store);
            $stats['bundled'] = (int)($html !== $updated);
            $html = $updated;
        }
        $ignore = $this->config->lines('loading/exclude', $store);
        $plan = $this->resources->plan($store);
        if ($runtime === '') {
            $plan['delay'] = [];
            $flags['embeds'] = $flags['blur'] = false;
        }
        $scripts = $plan['defer'] || $plan['async'] || $plan['footer'] || $plan['delay'];
        $hasImage = Opportunities::possible($this->scanner, $html, 'img', $ignore);
        $chooseHero = $flags['smart_priority'] && $flags['priority'] && $eager > 0;
        $flags['hero'] = null;
        if ($hasImage && ($chooseHero || $flags['adaptive'])) {
            $hero = Hero::choose($this->scanner, $html, $ignore, $hasImage);
            $flags['hero'] = $chooseHero ? $hero : null;
        }
        $video = $flags['video'] && Opportunities::video($this->scanner, $html);
        if ($flags['adaptive']) {
            // Explicit custom switches remain upper bounds, including on media-rich pages.
            $flags['compact'] = $flags['compact'] && ($hasImage || $video);
            $flags['print'] = $flags['print'] && $video;
            $stats['adaptive'] = $video ? Opportunities::AGGRESSIVE
                : ($hasImage ? Opportunities::BALANCED : Opportunities::SAFE);
        }
        if (!$hasImage && !$video && !$flags['compact'] && !$scripts && !$plan['hints']
            && !($runtime !== '' && ($flags['background'] || $flags['restore'] || $flags['blur']))
            && !($flags['print'] && Opportunities::possible($this->scanner, $html, 'link', []))
            && !(($flags['frames'] || $flags['embeds']) && Opportunities::possible($this->scanner, $html, 'iframe', $ignore))
            && preg_match('~</body\s*>~i', $html)) {
            if ($flags['adaptive']) {
                $stats['adaptive'] = Opportunities::PASS;
            }
            $stats['bypassed'] = 1;
            $stats['after'] = strlen($html);
            $stats['processing_us'] = intdiv(hrtime(true) - $start, 1000);
            return ['html' => $html, 'stats' => $stats, 'viewed' => []];
        }
        $viewed = [];
        $output = $footer = $previous = '';
        $offset = $picture = 0;
        $inHead = $complete = $hasRuntime = false;
        $hintsAt = null;
        foreach ($this->scanner->tokens($html) as $token) {
            $name = $token['name'];
            $attrs = $token['attrs'];
            $raw = $token['raw'];
            $between = substr($html, $offset, $token['start'] - $offset);
            if ($flags['compact'] && strlen($between) > 1 && trim($between) === ''
                && in_array($previous, self::STRUCTURAL, true) && in_array($name, self::STRUCTURAL, true)) {
                $stats['compact'] += strlen($between) - 1;
                $between = ' ';
            }
            $output .= $between;
            $previous = $name;
            $offset = $token['start'] + $token['length'];
            if ($inHead && ($name === 'script' || $name === 'style' || $name === 'head'
                || ($name === 'link' && strtolower($attrs['rel'] ?? '') === 'stylesheet'))) {
                $hintsAt ??= strlen($output);
            }
            if ($name === 'head') {
                $inHead = !$token['closing'];
            }
            if ($name === 'picture') {
                $picture = max(0, $picture + ($token['closing'] ? -1 : 1));
            }
            if ($name === 'script' && isset($attrs['data-kk-runtime'])) {
                $hasRuntime = true;
            }
            if ($name === 'script' && isset($attrs['src'])) {
                $stats['scripts']++;
                $stats['blocking'] += (int)($inHead && !isset($attrs['async']) && !isset($attrs['defer'])
                    && in_array(strtolower($attrs['type'] ?? ''), ['', 'text/javascript', 'application/javascript'], true));
            }
            if ($name === 'link') {
                $stats['styles'] += (int)(strtolower($attrs['rel'] ?? '') === 'stylesheet');
                if ($plan['hints']) {
                    unset($plan['hints'][$this->resources->hintKey($attrs)]);
                }
            }
            if ($token['closing'] && $name === 'body') {
                $complete = true;
                $output .= $footer;
                $footer = '';
                if (!$hasRuntime && $runtime !== '' && ($flags['background'] || $flags['restore'] || $flags['blur'] || $stats['delayed'] || $stats['embeds'])) {
                    $output .= Markup::add('<script></script>', 'script', [
                        'src' => $runtime, 'defer' => true, 'data-kk-runtime' => true,
                        'data-background' => (int)$flags['background'], 'data-restore' => (int)$flags['restore'],
                        'data-embeds' => (int)($stats['embeds'] > 0), 'data-delay' => (int)($stats['delayed'] > 0),
                        'data-blur' => (int)$flags['blur']
                    ]);
                    $stats['runtime']++;
                    $hasRuntime = true;
                }
            } elseif (!$token['closing'] && !$token['duplicate'] && !isset($attrs['data-kk-skip'])) {
                if ($name === 'img' && Markup::candidate($attrs, $ignore)) {
                    if ($flags['viewed'] && !$picture && !isset($attrs['srcset']) && count($viewed) < 12) {
                        $viewed[] = $attrs['src'];
                    }
                    $raw = $this->images->render($token, $store, $eager, $picture > 0, $flags, $stats);
                } elseif ($name === 'iframe' && !isset($attrs['srcdoc']) && Markup::candidate($attrs, $ignore)) {
                    if ($flags['embeds']) {
                        $raw = ThirdParty::embed($attrs, $raw);
                    }
                    if ($raw !== $token['raw']) {
                        $stats['embeds']++;
                    } elseif ($flags['frames'] && !isset($attrs['loading'])) {
                        $raw = Markup::add($raw, $name, ['loading' => 'lazy']);
                        $stats['frames']++;
                    }
                } elseif ($name === 'video' && $flags['video'] && !isset($attrs['preload']) && !isset($attrs['autoplay'])) {
                    $raw = Markup::add($raw, $name, ['preload' => 'metadata']);
                    $stats['video']++;
                } elseif ($name === 'script' && $scripts) {
                    $raw = $this->resources->script($token, $plan, $stats, $inHead, $footer);
                } elseif ($inHead && $name === 'link' && $flags['print']
                    && strtolower($attrs['media'] ?? '') === 'print' && strtolower($attrs['rel'] ?? '') === 'stylesheet'
                    && isset($attrs['href']) && !array_diff(array_keys($attrs), ['media', 'rel', 'href', 'type'])) {
                    $footer .= $raw;
                    $raw = '';
                    $stats['print']++;
                }
            }
            $output .= $raw;
        }
        if (!$complete || $footer !== '') {
            throw new \UnexpectedValueException('Expected a complete HTML page.');
        }
        if ($hintsAt !== null && $plan['hints']) {
            $output = substr_replace($output, implode('', $plan['hints']), $hintsAt, 0);
            $stats['hints'] = count($plan['hints']);
        }
        $output .= substr($html, $offset);
        $stats['after'] = strlen($output);
        $stats['processing_us'] = intdiv(hrtime(true) - $start, 1000);
        return ['html' => $output, 'stats' => $stats, 'viewed' => $viewed];
    }
}
