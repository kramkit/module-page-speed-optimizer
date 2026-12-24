'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(__dirname + '/../../view/frontend/web/js/delivery.js', 'utf8');
for (const hyva of [true, false]) {
    const targets = ['/media/hero.jpg', '//tracker.example/a.jpg', 'javascript:bad'].map(value => ({
        getAttribute() { return value; }, style: {}
    }));
    let handler, observer, reloads = 0;
    const window = {
        hyva,
        addEventListener(event, callback) {
            assert.equal(event, 'pageshow');
            handler = callback;
        },
        dispatchEvent(event) {
            assert.equal(event.type, 'reload-customer-section-data');
            reloads++;
        },
        require(list, callback) {
            assert.equal(list.join(), 'Magento_Customer/js/customer-data');
            callback({reload(sections, force) {
                assert.equal(sections.join(), 'cart');
                assert.equal(force, true);
                reloads++;
            }});
        }
    };
    window.require.defined = () => true;
    if (hyva) {
        window.IntersectionObserver = class {
            constructor(cb) { observer = cb; }
            observe() {}
            unobserve() {}
        };
    }
    const document = {currentScript: {getAttribute: key => ['data-background','data-restore'].includes(key) ? '1' : '0'}, querySelectorAll: () => targets};
    vm.runInNewContext(source, {window, document, CustomEvent: class {constructor(type) { this.type = type; }}});
    if (observer) {
        assert.equal(targets[0].style.backgroundImage, undefined);
        observer(targets.map(target => ({target, isIntersecting: true})));
    }
    assert.equal(targets[0].style.backgroundImage, 'url("/media/hero.jpg")');
    assert.equal(targets[1].style.backgroundImage, undefined);
    assert.equal(targets[2].style.backgroundImage, undefined);
    handler({persisted: false});
    assert.equal(reloads, 0);
    handler({persisted: true});
    assert.equal(reloads, 1);
}
console.log('Background delivery and restored-page checks passed.');

{
    const handlers = {}, events = {}, swaps = [];
    const frame = {tagName: 'IFRAME'};
    const wrap = {
        open: false, querySelector() { return {content: {firstElementChild: frame}}; },
        addEventListener(event, callback) { events[event] = callback; },
        replaceWith(element) { swaps.push(element); }
    };
    const delayed = {
        content: {firstElementChild: {
            tagName: 'SCRIPT', src: '/widget.js', nonce: 'approved',
            hasAttribute(attr) { return attr === 'integrity'; },
            getAttribute() { return 'sha384-value'; }
        }},
        replaceWith(element) { swaps.push(element); }
    };
    const preview = {
        style: {backgroundSize: 'contain'},
        getAttribute() { return '/media/preview.png'; },
        addEventListener(event, callback) { events[event] = callback; }
    };
    const window = {
        addEventListener(event, callback) { handlers[event] = callback; },
        removeEventListener(event) { delete handlers[event]; }
    };
    const document = {
        currentScript: {getAttribute: key => ['data-embeds', 'data-delay', 'data-blur'].includes(key) ? '1' : '0'},
        querySelectorAll(selector) {
            return [{'details[data-kk-embed]': wrap, 'template[data-kk-delay]': delayed, 'img[data-kk-preview]': preview}[selector]];
        },
        createElement(tag) {
            assert.equal(tag, 'script');
            return {setAttribute(attr, val) { this[attr] = val; }};
        }
    };
    vm.runInNewContext(source, {window, document});
    events.toggle();
    handlers.wheel({isTrusted: false});
    assert.equal(swaps.length, 0);
    handlers.keydown({isTrusted: true});
    assert.equal(swaps.length, 1);
    assert.equal(swaps[0].src, '/widget.js');
    assert.equal(swaps[0].integrity, 'sha384-value');
    assert.equal(swaps[0].nonce, 'approved');
    assert.equal(swaps[0].async, false);
    assert.deepEqual(handlers, {});
    wrap.open = true;
    events.toggle();
    assert.equal(swaps[1], frame);
    assert.equal(preview.style.backgroundImage, 'url("/media/preview.png")');
    events.load();
    assert.equal(preview.style.backgroundImage, '');
    assert.equal(preview.style.backgroundSize, 'contain');
}
console.log('Delayed scripts, facades and previews passed.');
