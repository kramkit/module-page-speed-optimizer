define([], function () {
    'use strict';

    return function (config, element) {
        const range = element.querySelector('input[type="range"]');
        const image = element.querySelector('.kkso-compare-optimized');
        const stage = element.querySelector('.kkso-compare-stage');
        const format = element.querySelector('select');

        range.addEventListener('input', function () {
            stage.style.setProperty('--kkso-compare-reveal', range.value + '%');
        });
        format.addEventListener('change', function () {
            image.src = format.value;
        });
    };
});
