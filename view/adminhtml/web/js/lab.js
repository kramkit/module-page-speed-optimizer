/* global define */
(function (factory) {
    'use strict';
    if (typeof module === 'object' && module.exports) {
        module.exports = factory(function (s) { return s; });
    } else {
        define(['mage/translate'], factory);
    }
}(function ($t) {
    'use strict';
    var MAX_IMAGE = 10 * 1024 * 1024, MAX_PIXELS = 16000000, MAX_REPORT = 2 * 1024 * 1024;
    function validReport(r) {
        function number(n) { return typeof n === 'number' && Number.isFinite(n) && n >= 0 && n <= 1e12; }
        function str(s) { return typeof s === 'string' && s.length <= 2048; }
        function side(s) {
            return s && (s.lcpMs === null || number(s.lcpMs)) && str(s.element) && number(s.blockingMs) &&
                Array.isArray(s.resources) && s.resources.length <= 1000 && s.resources.every(function (x) {
                    return x && str(x.url) && (x.kind === 'js' || x.kind === 'css') && number(x.bytes) &&
                        (x.unusedBytes === null || (number(x.unusedBytes) && x.unusedBytes <= x.bytes)) &&
                        (x.blockingMs === undefined || x.blockingMs === null || number(x.blockingMs)) && str(x.initiator) && str(x.module);
                });
        }
        return !!(r && r.version === 1 && ['mobile', 'desktop'].indexOf(r.device) !== -1 && ['home', 'product', 'category', 'cms', 'search'].indexOf(r.page) !== -1 && side(r.before) && side(r.after));
    }
    function difference(a, b, threshold, heat) {
        var changed = 0, i, delta;
        for (i = 0; i < a.length; i += 4) {
            delta = Math.max(Math.abs(a[i] - b[i]), Math.abs(a[i + 1] - b[i + 1]),
                Math.abs(a[i + 2] - b[i + 2]), Math.abs(a[i + 3] - b[i + 3]));
            if (delta > threshold) { changed++; }
            if (heat) { heat[i] = 235; heat[i + 1] = delta > threshold ? 38 : 240; heat[i + 2] = delta > threshold ? 45 : 240; heat[i + 3] = 255; }
        }
        return changed / (a.length / 4) * 100;
    }
    function init(config, root) {
        var q = function (role) { return root.querySelector('[data-role="' + role + '"]'); };
        var before = q('before'), after = q('after'), status = q('status'), visual = q('visual');
        var threshold = q('threshold'), allowed = q('allowed'), slider = q('slider');
        var compare = q('compare'), heat = q('heat'), images = null, pixels = null, percent = null, dirty = true, generation = 0;
        function load(file) {
            return new Promise(function (resolve, reject) {
                if (!file || file.size > MAX_IMAGE || file.type !== 'image/png') { reject(); return; }
                var url = URL.createObjectURL(file), image = new Image();
                image.onload = function () { URL.revokeObjectURL(url); if (!image.width || !image.height || image.width * image.height > MAX_PIXELS || image.width > 16384 || image.height > 16384) { reject(); } else { resolve(image); } };
                image.onerror = function () { URL.revokeObjectURL(url); reject(); };
                image.src = url;
            });
        }
        function valuesValid() {
            var t = Number(threshold.value), limit = Number(allowed.value);
            return threshold.value !== '' && allowed.value !== '' && Number.isFinite(t) && Number.isFinite(limit) && t >= 0 && t <= 255 && limit >= 0 && limit <= 100;
        }
        function statusUpdate() {
            if (!pixels) { return; }
            if (!valuesValid()) { status.textContent = $t('Enter a threshold from 0 to 255 and an allowed percentage from 0 to 100.'); visual.hidden = true; return; }
            visual.hidden = false;
            status.textContent = (percent <= Number(allowed.value) ? $t('Pass') : $t('Fail')) + ': ' + percent.toFixed(2) + '% ' + $t('changed pixels');
        }
        function drawSlider() {
            if (!pixels) { return; }
            var ctx = compare.getContext('2d'), cut = Math.round(compare.width * Number(slider.value) / 100);
            ctx.putImageData(pixels[0], 0, 0);
            if (cut) { ctx.putImageData(pixels[1], 0, 0, 0, 0, cut, compare.height); }
        }
        function calculate() {
            dirty = true;
            if (!pixels || !valuesValid()) { statusUpdate(); return; }
            var hc = heat.getContext('2d'), map = hc.createImageData(heat.width, heat.height);
            percent = difference(pixels[0].data, pixels[1].data, Number(threshold.value), map.data);
            hc.putImageData(map, 0, 0); dirty = false; statusUpdate();
        }
        function prepare() {
            var w = images[0].width, h = images[0].height;
            compare.width = heat.width = w; compare.height = heat.height = h;
            var ctx = compare.getContext('2d', {willReadFrequently: true});
            ctx.clearRect(0, 0, w, h); ctx.drawImage(images[0], 0, 0);
            var a = ctx.getImageData(0, 0, w, h);
            ctx.clearRect(0, 0, w, h); ctx.drawImage(images[1], 0, 0);
            pixels = [a, ctx.getImageData(0, 0, w, h)];
            drawSlider(); calculate();
        }
        function refresh() {
            var current = ++generation; images = null; pixels = null; percent = null; visual.hidden = true;
            if (!before.files[0] || !after.files[0]) { status.textContent = $t('Select both screenshots to compare.'); return; }
            status.textContent = $t('Loading screenshots…');
            Promise.all([load(before.files[0]), load(after.files[0])]).then(function (pair) {
                if (current !== generation) { return; }
                if (pair[0].width !== pair[1].width || pair[0].height !== pair[1].height) { throw new Error('dimensions'); }
                images = pair; prepare();
            }).catch(function () { if (current === generation) { status.textContent = $t('Use valid PNG files within the limits and with matching dimensions.'); } });
        }
        [before, after].forEach(function (el) { el.addEventListener('change', refresh); });
        threshold.addEventListener('input', calculate);
        allowed.addEventListener('input', function () { if (dirty) { calculate(); } else { statusUpdate(); } });
        slider.addEventListener('input', drawSlider);
        var report = q('report'), reportStatus = q('report-status'), output = q('report-output'), reportGeneration = 0;
        function line(tag, text, parent) { var el = document.createElement(tag); el.textContent = text; parent.appendChild(el); return el; }
        function render(r) {
            output.textContent = '';
            line('p', $t('Device') + ': ' + r.device + ' · ' + $t('Page') + ': ' + r.page, output);
            ['before', 'after'].forEach(function (key) {
                var s = r[key], heading = key === 'before' ? $t('Before') : $t('After'), totals = {js: 0, css: 0}, unknown = {js: 0, css: 0}, modules = Object.create(null);
                line('h4', heading, output);
                line('p', $t('LCP') + ': ' + (s.lcpMs === null ? $t('Not available') : s.lcpMs + ' ms') + ' · ' + $t('Blocking time') + ': ' + s.blockingMs + ' ms', output);
                line('p', $t('LCP element') + ': ' + s.element, output);
                s.resources.forEach(function (x) {
                    if (x.unusedBytes === null) { unknown[x.kind]++; return; }
                    totals[x.kind] += x.unusedBytes;
                    modules[x.module || $t('Unknown')] = (modules[x.module || $t('Unknown')] || 0) + x.unusedBytes;
                });
                line('p', $t('Known unused JS') + ': ' + totals.js + ' B · ' + $t('Known unused CSS') + ': ' + totals.css + ' B', output);
                if (unknown.js || unknown.css) { line('p', $t('Resources with unknown coverage') + ': JS ' + unknown.js + ' · CSS ' + unknown.css, output); }
                var detail = line('details', '', output); line('summary', $t('Module impact by known unused bytes'), detail);
                var list = line('ul', '', detail);
                Object.keys(modules).sort(function (a, b) { return modules[b] - modules[a]; }).slice(0, 20).forEach(function (name) { line('li', name + ': ' + modules[name] + ' B', list); });
                var resources = line('details', '', output); line('summary', $t('Resources and initiators (first 100)'), resources);
                var chains = line('ul', '', resources);
                s.resources.slice(0, 100).forEach(function (x) {
                    var coverage = x.unusedBytes === null ? $t('Unknown') : x.unusedBytes + ' B';
                    var blocking = typeof x.blockingMs === 'number' ? ' · ' + $t('Blocking time') + ': ' + x.blockingMs + ' ms' : '';
                    line('li', x.kind.toUpperCase() + ' · ' + x.url + ' · ' + $t('Unused') + ': ' + coverage + ' / ' + x.bytes + ' B' + blocking + ' · ' + $t('Initiator') + ': ' + (x.initiator || $t('Unknown')), chains);
                });
            });
        }
        report.addEventListener('change', function () {
            var current = ++reportGeneration, file = report.files[0]; output.textContent = '';
            if (!file) { reportStatus.textContent = $t('No report selected.'); return; }
            if (file.size > MAX_REPORT) { reportStatus.textContent = $t('The report exceeds the 2 MB limit.'); return; }
            file.text().then(function (text) { var data = JSON.parse(text); if (!validReport(data)) { throw new Error('invalid'); } if (current === reportGeneration) { render(data); reportStatus.textContent = $t('Report loaded locally.'); } }).catch(function () { if (current === reportGeneration) { reportStatus.textContent = $t('The report is invalid or could not be read.'); } });
        });
    }
    init.validReport = validReport; init.difference = difference;
    return init;
}));
