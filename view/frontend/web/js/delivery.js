(function (window, document) {
    'use strict';
    var script = document.currentScript;
    if (!script) {
        return;
    }
    function load(element) {
        var path = element.getAttribute('data-kk-background');
        if (path && /^\/(?!\/)[a-zA-Z0-9_./%+@=:,?&-]+$/.test(path)) {
            element.style.backgroundImage = 'url("' + path + '")';
        }
    }
    if (script.getAttribute('data-background') === '1') {
        var observer = window.IntersectionObserver && new window.IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    load(entry.target);
                    observer.unobserve(entry.target);
                }
            });
        }, {rootMargin: '320px 0px'});
        document.querySelectorAll('[data-kk-background]:not([data-kk-skip])').forEach(function (element) {
            if (observer) {
                observer.observe(element);
            } else {
                load(element);
            }
        });
    }
    if (script.getAttribute('data-embeds') === '1') {
        document.querySelectorAll('details[data-kk-embed]').forEach(function (wrap) {
            wrap.addEventListener('toggle', function () {
                var container = wrap.querySelector('template');
                if (wrap.open && container && container.content.firstElementChild) {
                    wrap.replaceWith(container.content.firstElementChild);
                }
            });
        });
    }
    if (script.getAttribute('data-blur') === '1') {
        document.querySelectorAll('img[data-kk-preview]').forEach(function (img) {
            if (img.complete || img.style.backgroundImage) {
                return;
            }
            var value = img.getAttribute('data-kk-preview');
            if (!/^(?:https?:\/\/[^/"\s]+)?\/(?!\/)[a-zA-Z0-9._%/-]+\.png$/.test(value)) {
                return;
            }
            var previous = img.style.backgroundSize;
            function clear() {
                img.style.backgroundImage = '';
                img.style.backgroundSize = previous;
            }
            img.style.backgroundImage = 'url("' + value + '")';
            img.style.backgroundSize = 'cover';
            img.addEventListener('load', clear, {once: true});
            img.addEventListener('error', clear, {once: true});
        });
    }
    if (script.getAttribute('data-delay') === '1') {
        var triggers = ['pointerdown', 'keydown', 'touchstart', 'wheel'];
        var started = false;
        function activate(event) {
            if (started || !event.isTrusted) {
                return;
            }
            started = true;
            triggers.forEach(function (name) { window.removeEventListener(name, activate, true); });
            document.querySelectorAll('template[data-kk-delay]').forEach(function (wrap) {
                var old = wrap.content.firstElementChild;
                if (!old || old.tagName !== 'SCRIPT' || !old.src) {
                    return;
                }
                var replacement = document.createElement('script');
                replacement.async = false;
                ['integrity', 'crossorigin', 'referrerpolicy', 'type'].forEach(function (attr) {
                    if (old.hasAttribute(attr)) {
                        replacement.setAttribute(attr, old.getAttribute(attr));
                    }
                });
                if (old.nonce) {
                    replacement.nonce = old.nonce;
                }
                replacement.src = old.src;
                wrap.replaceWith(replacement);
            });
        }
        triggers.forEach(function (name) {
            window.addEventListener(name, activate, {capture: true, passive: true});
        });
    }
    if (script.getAttribute('data-restore') === '1') {
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) {
                return;
            }
            if (window.hyva) {
                window.dispatchEvent(new CustomEvent('reload-customer-section-data'));
            } else if (typeof window.require === 'function' && window.require.defined
                && window.require.defined('Magento_Customer/js/customer-data')) {
                window.require(['Magento_Customer/js/customer-data'], function (sections) {
                    sections.reload(['cart'], true);
                });
            }
        });
    }
}(window, document));
