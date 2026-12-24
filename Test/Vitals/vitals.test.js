'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const script = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/js/vitals.js'), 'utf8');

function storefront(options = {}) {
    const requests = [];
    const observers = [];
    const docEvents = new Map();
    const events = new Map();
    let navigationReads = 0;
    const window = {
        location: {href: 'https://store.example.test/product?private=1', origin: 'https://store.example.test'},
        addEventListener: events.set.bind(events),
        removeEventListener: events.delete.bind(events),
        fetch: function (url, params) {
            requests.push({url, params, body: Object.fromEntries(params.body)});
            return Promise.resolve();
        },
        URLSearchParams,
        kramkitVitalsConsent: options.consent,
        kramkitVitalsConsentOnNavigation: options.previous
    };
    const document = {
        currentScript: {dataset: {endpoint: options.endpoint || '/kkspeed-vitals/beacon/index/', page: 'product'}},
        visibilityState: options.visibility || 'visible',
        cookie: options.cookie ?? 'form_key=AbC123DeF456GhI7',
        addEventListener: docEvents.set.bind(docEvents),
        removeEventListener: docEvents.delete.bind(docEvents)
    };
    const performance = {
        getEntriesByType(type) {
            assert.equal(type, 'navigation');
            navigationReads++;
            return [{responseStart: 215}];
        },
        interactionCount: 0,
        now: () => 1000
    };
    class Observer {
        static supportedEntryTypes = options.types || ['paint', 'largest-contentful-paint', 'event', 'first-input', 'layout-shift'];
        constructor(callback) {
            this.callback = callback;
            this.records = [];
            this.disconnected = false;
        }
        observe(config) {
            this.type = config.type;
            observers.push(this);
        }
        disconnect() {
            this.disconnected = true;
        }
        takeRecords() {
            return this.records.splice(0);
        }
    }
    window.PerformanceObserver = Observer;
    vm.runInNewContext(script, {
        document,
        window,
        navigator: {userAgent: options.ua || 'Mozilla/5.0 (Android 13; Mobile) Chrome/133.0.0.0'},
        fetch: window.fetch,
        URL,
        URLSearchParams,
        performance,
        PerformanceObserver: Observer
    });
    return {
        observers,
        requests,
        performance,
        navigationReads: () => navigationReads,
        consent(value) {
            window.kramkitVitalsConsent = value;
            events.get('kramkit:vitals-consent')?.();
        },
        entries(type, entries, queued = false) {
            const observer = observers.find(item => item.type === type && !item.disconnected);
            assert.ok(observer, type);
            if (queued) {
                observer.records.push(...entries);
            } else {
                observer.callback({getEntries: () => entries});
            }
        },
        hide() {
            document.visibilityState = 'hidden';
            docEvents.get('visibilitychange')?.();
            events.get('pagehide')?.();
        }
    };
}

test('no consent means no observers, navigation reads, or requests', () => {
    const page = storefront();
    assert.equal(page.observers.length, 0);
    page.hide();
    assert.equal(page.navigationReads(), 0);
    assert.deepEqual(page.requests, []);
});

test('a consented visit sends only finite metric fields and coarse classifications once', () => {
    const page = storefront({consent: true, previous: true});
    page.entries('paint', [{name: 'first-paint', startTime: 700}, {name: 'first-contentful-paint', startTime: 810}]);
    page.entries('largest-contentful-paint', [{
        startTime: 1651, url: 'https://store.example.test/media/private-asset', element: {tagName: 'IMG', id: 'secret'}
    }], true);
    page.entries('layout-shift', [
        {startTime: 2200, value: 0.02},
        {startTime: 2500, value: 0.06},
        {startTime: 2750, value: 0.7, hadRecentInput: true},
        {startTime: 3500, value: 0.05}
    ]);
    page.entries('event', [
        {interactionId: 7, duration: 230, startTime: 3900},
        {interactionId: 7, duration: 275, startTime: 3910},
        {interactionId: 14, duration: 105, startTime: 4100}
    ]);
    page.performance.interactionCount = 50;
    page.hide();
    assert.equal(page.navigationReads(), 1);
    assert.equal(page.requests.length, 1);
    const [request] = page.requests;
    assert.equal(request.url, 'https://store.example.test/kkspeed-vitals/beacon/index/');
    assert.equal(request.params.referrerPolicy, 'origin');
    assert.equal(request.params.mode, 'same-origin');
    assert.equal(request.params.keepalive, true);
    assert.equal(request.params.redirect, 'error');
    assert.deepEqual(request.body, {
        page: 'product', device: 'mobile', browser: 'chrome', consent: '1', form_key: 'AbC123DeF456GhI7',
        ttfb: '215', fcp: '810', lcp: '1651', inp: '105', cls: '80', lcp_element: 'image'
    });
    assert.ok(page.observers.every(observer => observer.disconnected));
});

test('new consent drops observations from before consent even with buffered entries', () => {
    const page = storefront();
    page.consent(true);
    page.entries('paint', [{name: 'first-contentful-paint', startTime: 650}]);
    page.entries('largest-contentful-paint', [
        {startTime: 920, element: {tagName: 'IMG'}},
        {startTime: 1050, element: {tagName: 'H1'}}
    ]);
    page.entries('layout-shift', [{startTime: 650, value: 0.8}]);
    page.entries('event', [{interactionId: 14, duration: 600, startTime: 900}]);
    page.hide();
    assert.equal(page.requests.length, 1);
    assert.equal(page.navigationReads(), 0);
    assert.deepEqual(Object.keys(page.requests[0].body).sort(),
        ['browser', 'consent', 'device', 'form_key', 'lcp', 'lcp_element', 'page']);
    assert.equal(page.requests[0].body.lcp, '1050');
    assert.equal(page.requests[0].body.lcp_element, 'text');
});

test('grant before script initialization still excludes pre-grant metrics without a prior navigation grant', () => {
    const page = storefront({consent: true});
    page.entries('paint', [{name: 'first-contentful-paint', startTime: 650}]);
    page.hide();
    assert.equal(page.navigationReads(), 0);
    assert.equal(page.requests.length, 0);
});

test('revocation disconnects observers and discards all pending data', () => {
    const page = storefront({consent: true, previous: true});
    page.entries('largest-contentful-paint', [{startTime: 780}]);
    page.consent(false);
    assert.ok(page.observers.every(observer => observer.disconnected));
    page.hide();
    assert.equal(page.requests.length, 0);
});

test('a new grant after revocation starts a fresh observation window', () => {
    const page = storefront({consent: true, previous: true});
    page.entries('largest-contentful-paint', [{startTime: 1800}]);
    page.consent(false);
    page.consent(true);
    page.entries('event', [{interactionId: 20, duration: 155, startTime: 1900}]);
    page.hide();
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].body.inp, '155');
    assert.equal(page.requests[0].body.ttfb, undefined);
    assert.equal(page.requests[0].body.lcp, undefined);
});

test('no request is sent to another origin, from a background load, or without a form key', () => {
    const foreign = storefront({consent: true, previous: true, endpoint: 'https://other.example.test/receive'});
    const background = storefront({consent: true, previous: true, visibility: 'hidden'});
    const noKey = storefront({consent: true, previous: true, cookie: 'form_key=invalid'});
    [foreign, background, noKey].forEach((page) => {
        page.hide();
        assert.equal(page.requests.length, 0);
    });
    assert.equal(foreign.observers.length, 0);
    assert.equal(background.observers.length, 0);
});

test('unsupported metrics are omitted and iPad and Safari are coarsely identified', () => {
    const page = storefront({
        consent: true, previous: true, types: [],
        ua: 'Mozilla/5.0 (iPad) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/605.1.15'
    });
    page.hide();
    assert.deepEqual(page.requests[0].body, {
        page: 'product', device: 'tablet', browser: 'safari', consent: '1', form_key: 'AbC123DeF456GhI7',
        ttfb: '215'
    });
});
