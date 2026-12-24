export const devices = Object.freeze({
    mobile: { width: 390, height: 844, deviceScaleFactor: 1, isMobile: true, hasTouch: true },
    desktop: { width: 1440, height: 900, deviceScaleFactor: 1, isMobile: false, hasTouch: false },
});

const usage = 'Usage: node dev/lab.mjs --url URL --before /path/store.html --after /path/candidate.html --out /private/folder --page home --device mobile [--base-path /shop]';
const pages = new Set(['home', 'category', 'product', 'cms', 'search']);
const maximumUrl = 1024;

export function parseArgs(args) {
    if (args.length === 1 && args[0] === '--help') {
        return { help: usage };
    }
    const names = ['url', 'before', 'after', 'out', 'page', 'device', 'base-path'];
    const values = {};
    for (let i = 0; i < args.length; i += 2) {
        const name = args[i].slice(2);
        if (!args[i].startsWith('--') || !names.includes(name) || Object.hasOwn(values, name)
            || !args[i + 1] || args[i + 1].startsWith('--')) {
            throw new Error(usage);
        }
        values[name] = args[i + 1];
    }
    if (names.slice(0, -1).some(name => !values[name]) || !pages.has(values.page)
        || !Object.hasOwn(devices, values.device)) {
        throw new Error(usage);
    }

    let url;
    try {
        url = new URL(values.url);
    } catch {
        throw new Error('Provide an absolute HTTP or HTTPS staging URL.');
    }
    if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password || url.search || url.hash
        || url.href.length > maximumUrl) {
        throw new Error('Provide a staging URL of at most 1024 characters without credentials, a query, or a fragment.');
    }

    const basePath = values['base-path'] ?? '';
    if (basePath && !/^\/(?:[A-Za-z0-9_-]+\/)*[A-Za-z0-9_-]+$/.test(basePath)) {
        throw new Error('Provide a Magento base path such as /shop without a trailing slash.');
    }

    return { ...values, url, basePath };
}

const staticExtensions = {
    stylesheet: /\.css$/i,
    script: /\.(?:js|mjs)$/i,
    image: /\.(?:png|jpe?g|gif|webp|avif|svg|ico)$/i,
    font: /\.(?:woff2?|ttf|otf)$/i,
};

export function staticRequest(rawUrl, method, type, origin, basePath) {
    const url = new URL(rawUrl);
    const extension = staticExtensions[type];
    if (method !== 'GET' || url.origin !== origin || !Object.hasOwn(staticExtensions, type)
        || url.username || url.password || url.search || url.hash || url.href.length > maximumUrl
        || !/^\/[A-Za-z0-9._/-]+$/.test(url.pathname) || !extension.test(url.pathname)) {
        return null;
    }
    const resourcePath = url.pathname.slice(basePath.length);
    return url.pathname.startsWith(basePath) && /^\/(?:pub\/)?(?:static|media)\//.test(resourcePath)
        ? url.href : null;
}

export function publicUrl(rawUrl, origin) {
    if (!rawUrl) {
        return '';
    }
    try {
        const url = new URL(rawUrl);
        const path = url.origin + url.pathname;
        return url.origin === origin && !url.username && !url.password && path.length <= maximumUrl ? path : '';
    } catch {
        return '';
    }
}

export function resourceKind(url) {
    const path = new URL(url).pathname;
    if (staticExtensions.stylesheet.test(path)) {
        return 'css';
    }
    return staticExtensions.script.test(path) ? 'js' : '';
}

export function moduleName(url) {
    const path = new URL(url).pathname;
    return path.match(/\/static\/(?:version\d+\/)?frontend\/[^/]+\/[^/]+\/[^/]+\/([A-Za-z][A-Za-z0-9]*_[A-Za-z][A-Za-z0-9]*)\//)?.[1] ?? '';
}

export function themeCss(url) {
    return /\/static\/(?:version\d+\/)?frontend\/[^/]+\/[^/]+\/[^/]+\/css\/.+\.css$/i.test(new URL(url).pathname);
}

function mergeRanges(ranges, length) {
    const sorted = ranges
        .map(([start, end]) => [Math.max(0, start), Math.min(end, length)])
        .filter(([start, end]) => start < end)
        .sort((a, b) => a[0] - b[0]);
    const merged = [];
    for (const [start, end] of sorted) {
        const previous = merged.at(-1);
        if (previous && start <= previous[1]) {
            previous[1] = Math.max(end, previous[1]);
        } else {
            merged.push([start, end]);
        }
    }
    return merged;
}

// V8 sends nested ranges in preorder. A child range overrides its containing range.
export function executedRanges(functions) {
    const executed = [];
    const ranges = functions.flatMap(entry => entry.ranges).filter(range => range.startOffset < range.endOffset);
    ranges.sort((a, b) => a.startOffset - b.startOffset || b.endOffset - a.endOffset || b.count - a.count);
    let cursor = 0;
    const active = [];
    for (const range of ranges) {
        while (active.length && active.at(-1).endOffset <= range.startOffset) {
            const previous = active.pop();
            if (previous.count > 0 && cursor < previous.endOffset) {
                executed.push([cursor, previous.endOffset]);
            }
            cursor = previous.endOffset;
        }
        if (active.at(-1)?.count > 0 && cursor < range.startOffset) {
            executed.push([cursor, range.startOffset]);
        }
        active.push(range);
        cursor = range.startOffset;
    }
    while (active.length) {
        const previous = active.pop();
        if (previous.count > 0 && cursor < previous.endOffset) {
            executed.push([cursor, previous.endOffset]);
        }
        cursor = Math.max(cursor, previous.endOffset);
    }
    return executed;
}

export function unusedBytes(source, usedRanges) {
    const bytes = Buffer.byteLength(source);
    if (!usedRanges) {
        return { bytes, unusedBytes: 0 };
    }
    const usedBytes = mergeRanges(usedRanges, source.length)
        .reduce((sum, [start, end]) => sum + Buffer.byteLength(source.slice(start, end)), 0);
    return { bytes, unusedBytes: Math.max(0, bytes - usedBytes) };
}

const sheetHasDependencies = /@(?:import|charset|namespace)\b|sourceMappingURL/i;
const ruleHasDependencies = /\\|(?:url|(?:-webkit-)?image-set|src|cross-fade|image)\s*\(/i;

// Keep complete top-level style rules and copy the original text verbatim.
export function safeRules(source, matchedRanges) {
    if (sheetHasDependencies.test(source)) {
        return [];
    }
    const candidates = [];
    const coverage = mergeRanges(matchedRanges, source.length);
    let coverageIndex = 0;
    let start = 0;
    let opening = -1;
    let depth = 0;
    let quote = '';
    let nested = false;
    let parentheses = 0;
    for (let index = 0; index < source.length; index += 1) {
        const char = source[index];
        if (char === '\\') {
            index += 1;
            continue;
        }
        if (quote) {
            if (char === quote) {
                quote = '';
            }
            continue;
        }
        if (char === '"' || char === "'") {
            quote = char;
            continue;
        }
        if (char === '/' && source[index + 1] === '*') {
            const stop = source.indexOf('*/', index + 2);
            if (stop < 0) {
                return [];
            }
            if (start === index) {
                start = stop + 2;
            }
            index = stop + 1;
            continue;
        }
        if (char === '(') {
            parentheses += 1;
        } else if (char === ')') {
            parentheses -= 1;
        }
        if (parentheses !== 0) {
            continue;
        }
        if (char === '{' && depth++ === 0) {
            opening = index;
            nested = false;
        } else if (char === '{') {
            nested = true;
        } else if (char === '}' && --depth === 0) {
            const selector = source.slice(start, opening).replace(/\/\*[\s\S]*?\*\//g, '').trim();
            const text = source.slice(start, index + 1).trim();
            while (coverage[coverageIndex]?.[1] <= opening) {
                coverageIndex += 1;
            }
            const range = coverage[coverageIndex];
            if (selector && !selector.startsWith('@') && !nested && !ruleHasDependencies.test(text)
                && range?.[0] <= opening && range[1] >= index + 1) {
                candidates.push({ selector, text });
            }
            start = index + 1;
        } else if (char === ';' && depth === 0) {
            start = index + 1;
        }
    }
    return depth === 0 && !quote && parentheses === 0 ? candidates : [];
}

export function summarizeResources(resources) {
    const grouped = new Map();
    for (const resource of resources) {
        const module = resource.module || 'Unattributed';
        const group = grouped.get(module) ?? { module, bytes: 0, unusedBytes: 0, blockingMs: 0 };
        group.bytes += resource.bytes;
        group.unusedBytes += resource.unusedBytes ?? 0;
        group.blockingMs += resource.blockingMs;
        grouped.set(module, group);
    }
    return [...grouped.values()].sort((a, b) => b.blockingMs - a.blockingMs || b.bytes - a.bytes
        || a.module.localeCompare(b.module, 'en'));
}

export function lcpCause(startTime, timing) {
    if (!Number.isFinite(startTime) || !timing || timing.responseEnd > startTime) {
        return null;
    }
    const phases = [
        { phase: 'resource discovery', ms: Math.round(timing.startTime) },
        { phase: 'resource loading', ms: Math.round(timing.responseEnd - timing.startTime) },
        { phase: 'render delay', ms: Math.round(startTime - timing.responseEnd) },
    ];
    return phases.sort((a, b) => b.ms - a.ms)[0];
}
