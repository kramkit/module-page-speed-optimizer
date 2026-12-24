<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Html;

/** Do not change consent managers, store bootstrap code, measurement or purchase flows. */
final class ThirdParty
{
    public static function protectedScript(string $url): bool
    {
        $name = strtolower(rawurldecode($url));
        return (bool)preg_match(
            '~(?:require(?:js)?(?:-config)?|jquery|mage/|magewire|mixins|payment|captcha|checkout|consent|'
            . 'analytics|google-analytics|googletag|googlead|doubleclick|gtag|gtm[./_-]|facebook\.net|fbevents|'
            . 'customer-data|section-config|onetrust|cookie|klarna|stripe|paypal|braintree|adyen|mollie|'
            . 'recaptcha|turnstile|sentry|alpine|hyva|kramkit_pagespeedoptimizer|csp|formkey|paywall)~i',
            $name
        );
    }

    public static function embed(array $attrs, string $raw): string
    {
        if (array_diff(array_keys($attrs), [
            'id', 'class', 'src', 'title', 'loading', 'width', 'height', 'frameborder', 'allow',
            'allowfullscreen', 'referrerpolicy', 'sandbox', 'style', 'aria-label', 'scrolling', 'name'
        ]) || preg_match('~consent|cookie|gdpr~i', ($attrs['class'] ?? '') . ($attrs['id'] ?? ''))) {
            return $raw;
        }
        $url = $attrs['src'] ?? '';
        if (preg_match('~^https://(?:(?:www\.)?youtube(?:-nocookie)?\.com/embed/|player\.vimeo\.com/video/)~i', $url)) {
            $label = (string)__('Load video');
        } elseif (preg_match('~^https://(?:www\.|maps\.)?google\.com/maps(?:/embed|\?)~i', $url)) {
            $label = (string)__('Load map');
        } else {
            return $raw;
        }
        return '<details data-kk-embed><summary>' . Markup::escape($label) . '</summary><template>'
            . $raw . '</template><noscript><a href="' . Markup::escape($url) . '" rel="noreferrer">'
            . Markup::escape($label) . '</a></noscript></details>';
    }

    public static function delay(array $attrs, string $markup): string
    {
        if (array_diff(array_keys($attrs), ['src', 'type', 'integrity', 'crossorigin', 'referrerpolicy', 'nonce'])
            || !preg_match('~^(?:https://[^/]+)?/(?!/)~iD', $attrs['src'])) {
            return $markup;
        }
        return '<template data-kk-delay>' . $markup . '</template>';
    }
}
