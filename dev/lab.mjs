import { mkdir, open, realpath, stat, unlink } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve, join } from 'node:path';
import {
    devices, executedRanges, lcpCause, moduleName, parseArgs, publicUrl, resourceKind, safeRules,
    staticRequest, summarizeResources, themeCss, unusedBytes,
} from './lab-model.mjs';

const maximumAsset = 8 * 1024 * 1024;
const maximumSnapshot = 8 * 1024 * 1024;
const maximumCapture = 32 * 1024 * 1024;
const maximumRequests = 256;
const observationMs = 3000;
const criticalLimit = 16 * 1024;
const contentTypes = {
    stylesheet: /^text\/css$/i,
    script: /^(?:application|text)\/(?:javascript|ecmascript|x-javascript)$/i,
    image: /^image\/(?:png|jpeg|gif|webp|avif|svg\+xml|x-icon|vnd\.microsoft\.icon)$/i,
    font: /^(?:font\/(?:woff2?|ttf|otf)|application\/(?:font-woff2?|x-font-ttf|octet-stream))$/i,
};
const snapshotPolicy = [
    "default-src 'none'", "script-src 'self' 'unsafe-inline'", "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data:", "font-src 'self' data:", "connect-src 'none'", "base-uri 'self'",
    "form-action 'none'", "object-src 'none'", "frame-src 'none'", "worker-src 'none'",
].join('; ');

async function readSnapshot(path) {
    const file = await open(path, 'r');
    try {
        const info = await file.stat();
        if (!info.isFile() || info.size === 0 || info.size > maximumSnapshot) {
            throw new Error('Each snapshot must be a regular, nonempty HTML file of at most 8 MiB.');
        }
        const data = Buffer.alloc(info.size + 1);
        let length = 0;
        while (length < data.length) {
            const { bytesRead } = await file.read(data, length, data.length - length, length);
            if (bytesRead === 0) {
                break;
            }
            length += bytesRead;
        }
        if (length !== info.size) {
            throw new Error('A snapshot changed while it was being read.');
        }
        return new TextDecoder('utf-8', { fatal: true }).decode(data.subarray(0, length));
    } finally {
        await file.close();
    }
}

async function fetchStatic(url, type, budget) {
    const response = await fetch(url, {
        credentials: 'omit',
        redirect: 'manual',
        referrerPolicy: 'no-referrer',
        signal: AbortSignal.timeout(6000),
    });
    const contentType = response.headers.get('content-type')?.split(';')[0].trim();
    if (response.status !== 200 || !contentTypes[type].test(contentType)
        || Number(response.headers.get('content-length')) > maximumAsset) {
        await response.body?.cancel();
        return null;
    }
    const chunks = [];
    let size = 0;
    for await (const chunk of response.body) {
        size += chunk.length;
        budget.bytes += chunk.length;
        if (size > maximumAsset || budget.bytes > maximumCapture) {
            return null;
        }
        chunks.push(chunk);
    }
    return { body: Buffer.concat(chunks, size), contentType };
}

function observe() {
    const result = { lcp: null, blockingMs: 0 };
    const handlers = {};
    let lcpObserver;
    let taskObserver;
    handlers.lcp = entries => {
        const entry = entries.at(-1);
        if (!entry) {
            return;
        }
        const path = [];
        for (let element = entry.element; element && path.length < 6; element = element.parentElement) {
            let position = 1;
            for (let sibling = element.previousElementSibling; sibling; sibling = sibling.previousElementSibling) {
                if (sibling.localName === element.localName) {
                    position += 1;
                }
            }
            const tag = /^[a-z][a-z0-9]*$/.test(element.localName) ? element.localName : '*';
            path.unshift(tag + ':nth-of-type(' + position + ')');
        }
        result.lcp = { startTime: entry.startTime, url: entry.url, element: path.join(' > ') };
    };
    handlers.longtask = entries => {
        result.blockingMs += entries.reduce((sum, entry) => sum + Math.max(0, entry.duration - 50), 0);
    };
    if (PerformanceObserver.supportedEntryTypes.includes('largest-contentful-paint')) {
        lcpObserver = new PerformanceObserver(list => handlers.lcp(list.getEntries()));
        lcpObserver.observe({ type: 'largest-contentful-paint', buffered: true });
    }
    if (PerformanceObserver.supportedEntryTypes.includes('longtask')) {
        taskObserver = new PerformanceObserver(list => handlers.longtask(list.getEntries()));
        taskObserver.observe({ type: 'longtask', buffered: true });
    }
    // Send only structural element labels and data from browser performance APIs.
    Object.defineProperty(globalThis, '__kramkitLabMetrics', {
        configurable: true,
        value() {
            if (lcpObserver) {
                handlers.lcp(lcpObserver.takeRecords());
                lcpObserver.disconnect();
            }
            if (taskObserver) {
                handlers.longtask(taskObserver.takeRecords());
                taskObserver.disconnect();
            }
            return {
                ...result,
                timing: performance.getEntriesByType('resource').map(entry => ({
                    url: entry.name, startTime: entry.startTime, responseEnd: entry.responseEnd,
                    duration: entry.duration, status: entry.renderBlockingStatus,
                })),
            };
        },
    });
}

async function collectCss(cdp, headers, delivery) {
    const { ruleUsage } = await cdp.send('CSS.stopRuleUsageTracking');
    const sheets = new Map();
    for (const header of [...headers.values()]) {
        if (delivery.get(header.sourceURL)?.kind === 'css' && !header.isInline && !header.isConstructed) {
            const { text } = await cdp.send('CSS.getStyleSheetText', { styleSheetId: header.styleSheetId });
            sheets.set(header.styleSheetId, { url: header.sourceURL, source: text, ranges: [] });
        }
    }
    for (const { styleSheetId, startOffset, endOffset, used } of ruleUsage) {
        if (used) {
            sheets.get(styleSheetId)?.ranges.push([startOffset, endOffset]);
        }
    }
    return [...sheets.values()];
}

async function criticalCss(page, sheets) {
    const hrefs = await page.evaluate(() => Array.from(document.styleSheets, sheet => ({
        href: sheet.href,
        media: sheet.media.mediaText.trim().toLowerCase(),
        disabled: sheet.disabled,
    })));
    const candidates = [];
    for (const { href, media, disabled } of hrefs) {
        if (!href || disabled || !['', 'all', 'screen'].includes(media) || !themeCss(href)
            || hrefs.filter(other => other.href === href).length !== 1) {
            continue;
        }
        const matches = sheets.filter(sheet => sheet.url === href);
        if (matches.length === 1) {
            candidates.push(...safeRules(matches[0].source, matches[0].ranges));
        }
        if (candidates.length >= 1000) {
            break;
        }
    }
    const selectors = candidates.slice(0, 1000).map(candidate => candidate.selector);
    const visible = await page.evaluate(values => values.map(selector => {
        // Match a pseudo-element's host only when its common suffix is explicit.
        const host = selector.replace(/::(?:before|after|marker)(?=\s*(?:,|$))/g, '');
        if (host.length > 1024) {
            return false;
        }
        try {
            for (const element of document.querySelectorAll(host)) {
                const rect = element.getBoundingClientRect();
                if (rect.width > 0 && rect.height > 0 && rect.bottom > 0 && rect.right > 0
                    && rect.top < innerHeight && rect.left < innerWidth) {
                    const visibility = getComputedStyle(element).visibility;
                    if (visibility !== 'hidden' && visibility !== 'collapse') {
                        return true;
                    }
                }
            }
        } catch {
            return false;
        }
        return false;
    }), selectors);

    let result = '/* First-viewport theme CSS candidate. Review the cascade and required notices before use. */\n';
    for (const [index, retained] of visible.entries()) {
        if (retained) {
            const addition = candidates[index].text + '\n';
            const limitNotice = '/* Candidate size limit reached. */\n';
            if (Buffer.byteLength(result) + Buffer.byteLength(addition + limitNotice) > criticalLimit) {
                return result + limitNotice;
            }
            result += addition;
        }
    }
    return result;
}

async function capture(browser, options, snapshot) {
    const { width, height, ...device } = devices[options.device];
    const context = await browser.newContext({
        ...device,
        viewport: { width, height },
        serviceWorkers: 'block',
        acceptDownloads: false,
        bypassCSP: false,
        colorScheme: 'light',
        locale: 'en-US',
        timezoneId: 'UTC',
        reducedMotion: 'reduce',
    });
    try {
        const page = await context.newPage();
        const cdp = await context.newCDPSession(page);
        const origin = options.url.origin;
        const delivered = new Map();
        const requests = new Map();
        const headers = new Map();
        const budget = { requests: 0, bytes: 0 };
        let served = false;

        cdp.on('CSS.styleSheetAdded', ({ header }) => headers.set(header.styleSheetId, header));
        cdp.on('CSS.styleSheetRemoved', ({ styleSheetId }) => headers.delete(styleSheetId));
        cdp.on('Network.requestWillBeSent', ({ request, initiator }) => {
            if (requests.size >= maximumRequests * 2 || !publicUrl(request.url, origin)) {
                return;
            }
            let stack = initiator.stack;
            let source = publicUrl(initiator.url, origin);
            while (!source && stack) {
                source = stack.callFrames.map(frame => publicUrl(frame.url, origin)).find(Boolean);
                stack = stack.parent;
            }
            const type = ['parser', 'script', 'preload', 'preflight', 'other'].includes(initiator.type)
                ? initiator.type : 'other';
            requests.set(request.url, { source: source || (type === 'parser' ? options.url.href : ''), type });
        });

        await cdp.send('DOM.enable');
        await cdp.send('CSS.enable');
        await cdp.send('CSS.startRuleUsageTracking');
        await cdp.send('Network.enable');
        await cdp.send('Debugger.enable');
        await cdp.send('Profiler.enable');
        await cdp.send('Profiler.startPreciseCoverage', { callCount: false, detailed: true });
        await context.addInitScript(observe);
        await context.route('**/*', async route => {
            const request = route.request();
            if (request.isNavigationRequest()) {
                if (!served && request.frame() === page.mainFrame()
                    && request.method() === 'GET' && request.url() === options.url.href) {
                    served = true;
                    return route.fulfill({
                        status: 200, body: snapshot, contentType: 'text/html; charset=utf-8',
                        headers: { 'content-security-policy': snapshotPolicy, 'cache-control': 'no-store' },
                    });
                }
                return route.abort();
            }
            const type = request.resourceType();
            const url = staticRequest(request.url(), request.method(), type, origin, options.basePath);
            if (!url || budget.requests >= maximumRequests || budget.bytes >= maximumCapture) {
                return route.abort();
            }
            budget.requests += 1;
            let asset;
            try {
                asset = await fetchStatic(url, type, budget);
            } catch {
                return route.abort();
            }
            if (!asset) {
                return route.abort();
            }
            const kind = resourceKind(url);
            if (kind) {
                delivered.set(url, { kind, bytes: asset.body.length, source: asset.body.toString('utf8') });
            }
            return route.fulfill({
                status: 200, ...asset,
                headers: { 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' },
            });
        });

        await page.goto(options.url.href, { waitUntil: 'domcontentloaded', timeout: 20000 });
        await new Promise(done => setTimeout(done, observationMs));
        const measurements = await page.evaluate(() => globalThis.__kramkitLabMetrics());
        const { result } = await cdp.send('Profiler.takePreciseCoverage');
        await cdp.send('Profiler.stopPreciseCoverage');
        const sheets = await collectCss(cdp, headers, delivered);
        const png = await page.screenshot({ animations: 'disabled', caret: 'hide', timeout: 10000 });
        const scripts = new Map();
        for (const entry of result) {
            if (delivered.get(entry.url)?.kind !== 'js') {
                continue;
            }
            const existing = scripts.get(entry.url) ?? [];
            existing.push(...executedRanges(entry.functions));
            scripts.set(entry.url, existing);
        }
        const timings = new Map(measurements.timing.map(entry => [entry.url, entry]));
        const resources = [...delivered.entries()].sort(([a], [b]) => a.localeCompare(b, 'en')).map(([url, asset]) => {
            let ranges = scripts.get(url);
            if (asset.kind === 'css') {
                const matching = sheets.filter(sheet => sheet.url === url && sheet.source === asset.source);
                ranges = matching.length ? matching.flatMap(sheet => sheet.ranges) : undefined;
            }
            const coverage = unusedBytes(asset.source, ranges);
            const timing = timings.get(url);
            const request = requests.get(url);
            const blocking = timing?.status === 'blocking';
            return {
                url: publicUrl(url, origin), kind: asset.kind, bytes: asset.bytes,
                unusedBytes: ranges === undefined ? null : Math.min(coverage.unusedBytes, asset.bytes),
                initiator: request?.source ?? '',
                module: moduleName(url), initiatorType: request?.type ?? 'other',
                coverageObserved: ranges !== undefined,
                blockingMs: blocking ? Math.round(timing.duration) : 0,
            };
        });

        const lcp = measurements.lcp;
        const timing = timings.get(lcp?.url);
        return {
            png,
            css: await criticalCss(page, sheets),
            report: {
                lcpMs: lcp ? Math.round(lcp.startTime) : null,
                element: lcp?.element ?? '',
                blockingMs: Math.round(measurements.blockingMs),
                resources,
                modules: summarizeResources(resources),
                bottlenecks: [...resources].sort((a, b) => b.blockingMs - a.blockingMs
                    || (b.unusedBytes ?? 0) - (a.unusedBytes ?? 0))
                    .filter(resource => resource.blockingMs > 0 || resource.unusedBytes > 0).slice(0, 10),
                lcpResource: publicUrl(lcp?.url, origin),
                lcpCause: lcpCause(lcp?.startTime, timing),
            },
        };
    } finally {
        await context.close();
    }
}

async function playwright() {
    if (process.env.KRAMKIT_PLAYWRIGHT_PATH) {
        return createRequire(import.meta.url)(resolve(process.env.KRAMKIT_PLAYWRIGHT_PATH));
    }
    try {
        return await import('playwright');
    } catch (error) {
        if (error.code === 'ERR_MODULE_NOT_FOUND') {
            throw new Error('Install Playwright in a private tools directory and set KRAMKIT_PLAYWRIGHT_PATH to its package path.');
        }
        throw error;
    }
}

async function outputDirectory(path) {
    await mkdir(path, { mode: 0o700, recursive: true });
    const directory = await realpath(path);
    const info = await stat(directory);
    if (!info.isDirectory() || (info.mode & 0o077) !== 0 || info.uid !== process.getuid()) {
        throw new Error('Use an output directory owned by the current user with mode 0700.');
    }
    return directory;
}

async function writeOutput(directory, outputs) {
    const written = [];
    try {
        for (const [name, content] of outputs) {
            const path = join(directory, name);
            const file = await open(path, 'wx', 0o600);
            written.push(path);
            try {
                await file.writeFile(content);
            } finally {
                await file.close();
            }
        }
    } catch (error) {
        await Promise.all(written.map(path => unlink(path)));
        throw error;
    }
}

async function main() {
    const options = parseArgs(process.argv.slice(2));
    if (options.help) {
        process.stdout.write(options.help + '\n');
        return;
    }
    const [beforeHtml, afterHtml] = await Promise.all([readSnapshot(options.before), readSnapshot(options.after)]);
    const directory = await outputDirectory(options.out);
    const { chromium } = await playwright();
    const browser = await chromium.launch({
        headless: true,
        chromiumSandbox: true,
        proxy: { server: 'http://127.0.0.1:9', bypass: '<-loopback>' },
        args: ['--disable-background-networking', '--dns-prefetch-disable'],
    });
    try {
        const before = await capture(browser, options, beforeHtml);
        const after = await capture(browser, options, afterHtml);
        const report = { version: 1, device: options.device, page: options.page, before: before.report, after: after.report };
        const data = JSON.stringify(report, null, 2) + '\n';
        if (Buffer.byteLength(data) > 2 * 1024 * 1024) {
            throw new Error('The capture report exceeds 2 MiB.');
        }
        await writeOutput(directory, [
            ['before.png', before.png], ['after.png', after.png], ['critical.css', after.css], ['report.json', data],
        ]);
        process.stdout.write('Saved report.json, before.png, after.png and critical.css.\n');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    const message = error.message.split('\n')[0].replace(/https?:\/\/[^\s]+/g, 'the staging URL');
    process.stderr.write('Capture failed. ' + message + '\n');
    process.exitCode = 1;
});
