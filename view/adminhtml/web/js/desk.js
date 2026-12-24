define([], function () {
    'use strict';
    return function (config, element) {
        var wizard = element.querySelector('.kkso-wizard');
        if (!wizard) {
            return;
        }
        var switches = Array.from(wizard.querySelectorAll('[data-option]'));
        var custom = wizard.querySelector('[name="profile"][value="custom"]');
        var adaptive = wizard.querySelector('[data-option="general/adaptive"]');
        var note = wizard.querySelector('[data-adaptive-note]');
        var watch = wizard.querySelector('[data-watch]');
        var baseline = wizard.querySelector('[name="baseline"]');
        var live = wizard.querySelector('[name="mode"][value="live"]');
        function explain() {
            if (note && adaptive) {
                note.hidden = !adaptive.checked;
            }
            if (watch && live) {
                watch.hidden = !live.checked;
                if (baseline) {
                    baseline.disabled = !live.checked;
                }
            }
        }
        function mark(box) {
            box.parentElement.classList.toggle('kkso-changed', box.checked !== (box.dataset.current === '1'));
        }
        function select(input) {
            var values = JSON.parse(input.dataset.options);
            switches.forEach(function (box) {
                box.checked = values[box.dataset.option] === '1';
                mark(box);
            });
            explain();
        }
        wizard.querySelectorAll('[name="profile"]').forEach(function (profile) {
            profile.addEventListener('change', function () { select(profile); });
        });
        switches.forEach(function (box) {
            box.addEventListener('change', function () {
                custom.checked = true;
                var values = {};
                switches.forEach(function (item) { values[item.dataset.option] = item.checked ? '1' : '0'; });
                custom.dataset.options = JSON.stringify(values);
                mark(box);
                explain();
            });
        });
        wizard.querySelectorAll('[name="mode"]').forEach(function (mode) {
            mode.addEventListener('change', explain);
        });
        select(wizard.querySelector('[name="profile"]:checked'));
    };
});
