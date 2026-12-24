'use strict';
const assert = require('node:assert/strict');
const lab = require('../../view/adminhtml/web/js/lab.js');
const side = {lcpMs: null, element: 'main', blockingMs: 42, resources: [{url: '/a.js', kind: 'js', bytes: 100, unusedBytes: 20, initiator: 'main', module: 'Example'}]};
const report = {version: 1, device: 'mobile', page: 'home', before: side, after: side};
assert.equal(lab.validReport(report), true);
assert.equal(lab.validReport({...report, version: 2}), false);
assert.equal(lab.validReport({...report, before: {...side, resources: [{...side.resources[0], unusedBytes: 101}]}}), false);
assert.equal(lab.validReport({...report, after: {...side, blockingMs: Infinity}}), false);
const a = new Uint8ClampedArray([0, 0, 0, 255, 0, 0, 0, 255]);
const b = new Uint8ClampedArray([0, 0, 0, 255, 20, 0, 0, 255]);
const heat = new Uint8ClampedArray(8);
assert.equal(lab.difference(a, b, 10, heat), 50);
assert.equal(lab.difference(a, b, 20), 0);
assert.equal(heat[5], 38);

for (const device of ['mobile', 'desktop']) {
    for (const page of ['home', 'product', 'category', 'cms', 'search']) {
        assert.equal(lab.validReport({...report, device, page}), true);
    }
}
assert.equal(lab.validReport({...report, device: 'tablet'}), false);
assert.equal(lab.validReport({...report, page: 'checkout'}), false);
assert.equal(lab.validReport({...report, before: {...side, resources: [{...side.resources[0], unusedBytes: null, blockingMs: 5}]}}), true);
assert.equal(lab.validReport({...report, before: {...side, resources: [{...side.resources[0], blockingMs: -1}]}}), false);
