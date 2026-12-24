import test from 'node:test';
import assert from 'node:assert/strict';
import {
    executedRanges, lcpCause, moduleName, parseArgs, publicUrl, safeRules, staticRequest, summarizeResources,
    themeCss, unusedBytes,
} from '../../dev/lab-model.mjs';

const origin = 'https://staging.example.test';
const argumentsFor = url => [
    '--url', url, '--before', '/private/before.html', '--after', '/private/after.html',
    '--out', '/private/results', '--page', 'product', '--device', 'mobile',
];

test('the CLI requires an explicit snapshot pair, page type, device and bare staging URL', () => {
    const options = parseArgs(argumentsFor(origin + '/item.html'));
    assert.equal(options.page, 'product');
    assert.equal(options.device, 'mobile');
    assert.equal(options.url.href, origin + '/item.html');
    assert.throws(() => parseArgs(argumentsFor(origin + '/item.html?account=someone')));
    assert.throws(() => parseArgs(argumentsFor('https://user:pass@staging.example.test/')));
    assert.throws(() => parseArgs([...argumentsFor(origin), '--device', 'desktop']));
    assert.throws(() => parseArgs([...argumentsFor(origin), '--base-path', '//other']));
    assert.throws(() => parseArgs(argumentsFor(origin).map(value => value === 'product' ? 'checkout' : value)));
});

test('static replay restricts URL, origin, method and resource type', () => {
    assert.equal(staticRequest(origin + '/static/version1/main.css', 'GET', 'stylesheet', origin, ''),
        origin + '/static/version1/main.css');
    assert.equal(staticRequest(origin + '/shop/pub/media/theme/hero.webp', 'GET', 'image', origin, '/shop'),
        origin + '/shop/pub/media/theme/hero.webp');
    for (const [url, method, type, base] of [
        [origin + '/static/main.css?customer=5', 'GET', 'stylesheet', ''],
        [origin + '/static/a.css', 'POST', 'stylesheet', ''],
        [origin + '/static/a.css', 'GET', 'fetch', ''],
        [origin + '/static/a.js', 'GET', 'stylesheet', ''],
        [origin + '/static/%2e%2e/account/a.css', 'GET', 'stylesheet', ''],
        [origin + '/shop/static/images/a.js', 'GET', 'script', ''],
        [origin + '/shopkeeper/static/a.js', 'GET', 'script', '/shop'],
        ['https://cdn.example.test/static/a.js', 'GET', 'script', ''],
    ]) {
        assert.equal(staticRequest(url, method, type, origin, base), null);
    }
});

test('report URLs discard query strings, fragments and foreign initiators', () => {
    assert.equal(publicUrl(origin + '/static/main.css?customer=5#personal', origin), origin + '/static/main.css');
    assert.equal(publicUrl('https://example.test/secret?value=5', origin), '');
    assert.equal(publicUrl('data:image/svg+xml,data', origin), '');
    assert.equal(publicUrl(origin + '/' + 'a'.repeat(1024), origin), '');
});

test('deployed Magento paths supply module attribution and theme CSS classification', () => {
    const assets = origin + '/static/version123/frontend/Example/blank/en_US/';
    assert.equal(moduleName(assets + 'Magento_Catalog/js/item.js'), 'Magento_Catalog');
    assert.equal(moduleName(assets + 'css/styles.css'), '');
    assert.equal(themeCss(assets + 'css/styles.css'), true);
    assert.equal(themeCss(assets + 'Magento_Catalog/css/module.css'), false);
});

test('nested JavaScript counts override containing counts and byte totals handle Unicode', () => {
    const used = executedRanges([
        { ranges: [{ startOffset: 0, endOffset: 12, count: 1 }, { startOffset: 2, endOffset: 10, count: 0 }] },
        { ranges: [{ startOffset: 4, endOffset: 6, count: 1 }] },
    ]);
    assert.deepEqual(used, [[0, 2], [4, 6], [10, 12]]);
    assert.deepEqual(unusedBytes('aäß国🎉', [[0, 2], [4, 6]]), { bytes: 12, unusedBytes: 5 });
    assert.deepEqual(unusedBytes('abc', undefined), { bytes: 3, unusedBytes: 0 });
    assert.deepEqual(unusedBytes('abc', []), { bytes: 3, unusedBytes: 3 });
});

test('CSS selection preserves original rules in source order without copying dependent or nested rules', () => {
    const css = '@media screen { .hero { display: block } }\n'
        + '.hero { color: red; content: "a;b{}" }\n'
        + '.image { background: url(../image.png); }\n'
        + '.other { color: green }\n'
        + '.hero { color: blue }';
    const used = [[0, css.indexOf('.other')], [css.lastIndexOf('.hero'), css.length]];
    assert.deepEqual(safeRules(css, used), [
        { selector: '.hero', text: '.hero { color: red; content: "a;b{}" }' },
        { selector: '.hero', text: '.hero { color: blue }' },
    ]);
    assert.deepEqual(safeRules('@charset "utf-8"; ' + css, [[0, 1000]]), []);
    assert.deepEqual(safeRules(css + '\n/*# sourceMappingURL=store.css.map */', [[0, 1000]]), []);
});

test('diagnostics rank resource groups and identify the longest measured LCP segment', () => {
    assert.deepEqual(summarizeResources([
        { module: 'Magento_Catalog', bytes: 100, unusedBytes: 50, blockingMs: 40 },
        { module: '', bytes: 100, unusedBytes: 50, blockingMs: 50 },
        { module: 'Magento_Catalog', bytes: 100, unusedBytes: 50, blockingMs: 30 },
    ]), [
        { module: 'Magento_Catalog', bytes: 200, unusedBytes: 100, blockingMs: 70 },
        { module: 'Unattributed', bytes: 100, unusedBytes: 50, blockingMs: 50 },
    ]);
    assert.deepEqual(lcpCause(300, { startTime: 50, responseEnd: 250 }), { phase: 'resource loading', ms: 200 });
    assert.equal(lcpCause(200, { startTime: 100, responseEnd: 250 }), null);
});
