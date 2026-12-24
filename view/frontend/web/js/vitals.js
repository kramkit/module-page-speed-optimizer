(function () {
    'use strict';

    const script = document.currentScript;
    if (!script || !script.dataset.endpoint || !script.dataset.page || !window.PerformanceObserver
        || !window.fetch || !window.URLSearchParams || document.prerendering) {
        return;
    }
    const endpoint = new URL(script.dataset.endpoint, window.location.href);
    if (endpoint.origin !== window.location.origin || !/^https?:$/.test(endpoint.protocol)) {
        return;
    }

    const consentEvent = 'kramkit:vitals-consent';
    const types = PerformanceObserver.supportedEntryTypes || [];
    const observers = [];
    let collection = null;
    let finished = false;

    function observe(type, consume, options) {
        if (!types.includes(type)) {
            return false;
        }
        try {
            const observer = new PerformanceObserver(function (list) {
                if (collection && window.kramkitVitalsConsent === true) {
                    list.getEntries().forEach(consume);
                }
            });
            observer.observe(Object.assign({type: type, buffered: true}, options));
            observers.push({observer: observer, consume: consume});
            return true;
        } catch (error) {
            return false;
        }
    }

    function clsEntry(entry) {
        if (entry.hadRecentInput || entry.startTime < collection.start || !Number.isFinite(entry.value)) {
            return;
        }
        const shift = collection.shift;
        if (shift.previous === null || entry.startTime - shift.previous >= 1000
            || entry.startTime - shift.first >= 5000) {
            shift.first = entry.startTime;
            shift.total = 0;
        }
        shift.total += entry.value;
        shift.previous = entry.startTime;
        shift.worst = Math.max(shift.worst, shift.total);
    }

    function interactionEntry(entry) {
        if (entry.startTime < collection.start || !Number.isFinite(entry.duration)
            || (!entry.interactionId && entry.entryType !== 'first-input')) {
            return;
        }
        const interactions = collection.interactions;
        const id = entry.interactionId || 'first';
        const existing = interactions.find(function (item) {
            return item.id === id;
        });
        if (existing) {
            existing.duration = Math.max(existing.duration, entry.duration);
        } else {
            interactions.push({id: id, duration: entry.duration});
        }
        interactions.sort(function (a, b) { return b.duration - a.duration; });
        if (interactions.length > 10) {
            interactions.pop();
        }
    }

    function start(previousConsent) {
        if (finished || collection || document.visibilityState !== 'visible') {
            return;
        }
        collection = {
            start: previousConsent ? 0 : performance.now(),
            interactionCount: previousConsent ? 0 : (performance.interactionCount || 0),
            metrics: {},
            interactions: [],
            shift: {first: 0, previous: null, total: 0, worst: 0}
        };
        if (previousConsent) {
            const navigation = performance.getEntriesByType('navigation')[0];
            if (navigation && navigation.responseStart > 0) {
                collection.metrics.ttfb = navigation.responseStart;
            }
        }
        observe('paint', function (entry) {
            if (entry.name === 'first-contentful-paint' && entry.startTime >= collection.start) {
                collection.metrics.fcp = entry.startTime;
            }
        });
        observe('largest-contentful-paint', function (entry) {
            if (entry.startTime >= collection.start) {
                collection.metrics.lcp = entry.startTime;
                const tag = entry.element?.tagName?.toUpperCase() || '';
                collection.lcpElement = entry.url || /^(IMG|IMAGE|VIDEO)$/.test(tag) ? 'image' : (tag ? 'text' : 'other');
            }
        });
        // A partial visit cannot establish that its CLS was zero before consent.
        collection.clsObserved = observe('layout-shift', clsEntry);
        observe('event', interactionEntry, {durationThreshold: 16});
        observe('first-input', interactionEntry);
    }

    function stop() {
        observers.splice(0).forEach(function (item) { item.observer.disconnect(); });
        collection = null;
    }

    function consentChanged() {
        if (window.kramkitVitalsConsent === true) {
            start(false);
        } else {
            stop();
        }
    }

    function dimensions() {
        const ua = navigator.userAgent || '';
        let device = 'desktop';
        if (/iPad|Tablet|Android(?!.*Mobile)/i.test(ua)
            || (/Macintosh/i.test(ua) && navigator.maxTouchPoints > 1)) {
            device = 'tablet';
        } else if (navigator.userAgentData?.mobile === true || /Mobile|iPhone|iPod/i.test(ua)) {
            device = 'mobile';
        }

        let browser = 'other';
        if (/Edg(?:A|iOS)?\//i.test(ua)) {
            browser = 'edge';
        } else if (/Firefox\/|FxiOS\//i.test(ua)) {
            browser = 'firefox';
        } else if (/OPR\/|Opera\/|SamsungBrowser\/|UCBrowser\/|Vivaldi\/|YaBrowser\//i.test(ua)) {
            browser = 'other';
        } else if (/Chrome\/|CriOS\//i.test(ua)) {
            browser = 'chrome';
        } else if (/Version\/.*Safari\//i.test(ua)) {
            browser = 'safari';
        }
        return {device: device, browser: browser};
    }

    function complete() {
        if (finished) {
            return;
        }
        finished = true;
        window.removeEventListener(consentEvent, consentChanged);
        document.removeEventListener('visibilitychange', hidden);
        window.removeEventListener('pagehide', complete);
        if (!collection || window.kramkitVitalsConsent !== true) {
            stop();
            return;
        }
        observers.forEach(function (item) { item.observer.takeRecords().forEach(item.consume); });
        const metrics = collection.metrics;
        const lcpElement = collection.lcpElement;
        if (collection.clsObserved && (collection.start === 0 || collection.shift.previous !== null)) {
            metrics.cls = collection.shift.worst;
        }
        if (collection.interactions.length) {
            const interactionCount = Math.max(0, (performance.interactionCount || 0) - collection.interactionCount);
            const rank = Math.min(collection.interactions.length - 1, Math.floor(interactionCount / 50));
            metrics.inp = collection.interactions[rank].duration;
        }
        stop();

        const key = document.cookie.match(/(?:^|;\s*)form_key=([a-zA-Z0-9]{16})(?:;|$)/);
        if (!key || !Object.keys(metrics).length) {
            return;
        }
        const segments = dimensions();
        const body = new URLSearchParams({
            page: script.dataset.page,
            device: segments.device,
            browser: segments.browser,
            form_key: key[1],
            consent: '1'
        });
        Object.keys(metrics).forEach(function (metric) {
            const cls = metric === 'cls';
            const value = metrics[metric] * (cls ? 1000 : 1);
            if (Number.isFinite(value) && value >= 0) {
                const bound = cls ? 10000 : 120000;
                body.set(metric, Math.min(bound, Math.round(value)));
            }
        });
        if (body.has('lcp')) {
            body.set('lcp_element', lcpElement);
        }
        fetch(endpoint.href, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            mode: 'same-origin',
            redirect: 'error',
            referrerPolicy: 'origin',
            keepalive: true
        }).catch(function () {});
    }

    function hidden() {
        if (document.visibilityState === 'hidden') {
            complete();
        }
    }

    window.addEventListener(consentEvent, consentChanged);
    document.addEventListener('visibilitychange', hidden);
    window.addEventListener('pagehide', complete);
    if (window.kramkitVitalsConsent === true) {
        start(window.kramkitVitalsConsentOnNavigation === true);
    }
}());
