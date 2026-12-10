import { chromium } from 'playwright';
import { mkdir, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';

const [baseUrl, output] = process.argv.slice(2);
const origin = new URL(baseUrl);
if (process.env.GITHUB_ACTIONS !== 'true' || process.env.APP_ENV !== 'testing'
    || process.env.DB_DATABASE !== 'ilmu360_discovery_benchmark'
    || origin.href !== 'http://127.0.0.1:8099/' || !output) {
    throw new Error('Disposable loopback discovery benchmark only.');
}

const routes = ['/', '/majlis', '/institusi', '/penceramah', '/rujukan', '/tempat'];
const searchTerms = ['Kuliah Maghrib', 'تفسير', 'مجليس علمو'];
const viewport = { width: 390, height: 844 };
const network = { offline: false, latency: 80, downloadThroughput: 10_000_000 / 8, uploadThroughput: 2_000_000 / 8, connectionType: 'cellular4g' };
const searchSamples = 20;
const navigationSamples = 3;
const report = {
    policy_version: 'discovery-v3',
    revision: process.env.GITHUB_SHA ?? null,
    tier: process.env.TIER ?? null,
    method: {
        viewport, device_scale_factor: 2, cpu_throttle: 4, network,
        navigation_samples_per_route: navigationSamples, search_samples: searchSamples,
        search: 'Single final text input, including Livewire debounce, network, server and two animation frames after the matching populated result is rendered.',
        cache: 'Fresh browser context per navigation; application cache state is not controlled. Search repeats use one primed browser context.',
        limitations: 'Laboratory measurements, not field Core Web Vitals. Third-party origins are excluded and recorded; no production traffic or field INP is represented.',
    },
    routes: {}, searches: [], errors: [],
};

function percentile(values, q) {
    return values.length ? [...values].sort((a, b) => a - b)[Math.ceil(values.length * q) - 1] : null;
}

const browser = await chromium.launch();
report.browser = browser.version();

async function checkpoint() {
    await mkdir(dirname(output), { recursive: true });
    await writeFile(output, JSON.stringify(report, null, 2) + '\n');
}

async function newPage() {
    const context = await browser.newContext({ viewport, deviceScaleFactor: 2, isMobile: true, hasTouch: true, serviceWorkers: 'block' });
    const excluded = new Set();
    await context.route('**/*', async route => {
        if (new URL(route.request().url()).origin !== origin.origin) {
            excluded.add(new URL(route.request().url()).origin);
            await route.abort();
        } else {
            await route.continue();
        }
    });
    await context.addInitScript(() => {
        const measurements = { lcp: null, cls: 0, lastInput: null };
        let shiftStart = null;
        let previousShift = null;
        let shiftSum = 0;
        window.discoveryLab = measurements;
        if (PerformanceObserver.supportedEntryTypes.includes('largest-contentful-paint')) {
            new PerformanceObserver(list => {
                for (const entry of list.getEntries()) measurements.lcp = entry.startTime;
            }).observe({ type: 'largest-contentful-paint', buffered: true });
        }
        if (PerformanceObserver.supportedEntryTypes.includes('layout-shift')) {
            new PerformanceObserver(list => {
                for (const entry of list.getEntries()) {
                    if (entry.hadRecentInput) continue;
                    if (shiftStart === null || entry.startTime - previousShift >= 1000 || entry.startTime - shiftStart >= 5000) {
                        shiftStart = entry.startTime;
                        shiftSum = 0;
                    }
                    shiftSum += entry.value;
                    previousShift = entry.startTime;
                    measurements.cls = Math.max(measurements.cls, shiftSum);
                }
            }).observe({ type: 'layout-shift', buffered: true });
        }
        document.addEventListener('input', event => {
            if (event.target?.id === 'event-search') measurements.lastInput = performance.now();
        }, true);
    });
    const page = await context.newPage();
    const cdp = await context.newCDPSession(page);
    await cdp.send('Network.enable');
    await cdp.send('Network.emulateNetworkConditions', network);
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    return { context, page, excluded };
}

try {
    for (const path of routes) {
        report.routes[path] = { samples: [] };
        for (let sample = 0; sample < navigationSamples; sample++) {
            const { context, page, excluded } = await newPage();
            try {
                const response = await page.goto(new URL(path, origin).href, { waitUntil: 'load', timeout: 45_000 });
                if (response?.status() !== 200 || new URL(page.url()).pathname !== path) throw new Error('Navigation failed: ' + path);
                await page.evaluate(() => document.fonts.ready);
                await page.waitForTimeout(1000);
                const data = await page.evaluate(() => ({ lcp_ms: window.discoveryLab.lcp, cls: window.discoveryLab.cls }));
                if (!Number.isFinite(data.lcp_ms) || !Number.isFinite(data.cls)) throw new Error('Missing lab metric: ' + path);
                report.routes[path].samples.push({ ...data, excluded_origins: [...excluded].sort() });
            } finally {
                await context.close();
                await checkpoint();
            }
        }
        const row = report.routes[path];
        row.lcp_p75_ms = percentile(row.samples.map(s => s.lcp_ms), 0.75);
        row.cls_p75 = percentile(row.samples.map(s => s.cls), 0.75);
        if (row.lcp_p75_ms > 2500 || row.cls_p75 > 0.1) report.errors.push(path + ': provisional mobile lab navigation target missed');
    }

    const { context, page, excluded } = await newPage();
    try {
        await page.goto(new URL('/majlis?filters_panel=closed', origin).href, { waitUntil: 'load', timeout: 45_000 });
        await page.waitForFunction(() => Boolean(window.Livewire) && document.querySelector('#event-results article') !== null);
        const input = page.locator('#event-search');
        let livewireRequests = 0;
        let failedRequests = 0;
        const isLivewireUpdate = request => {
            if (request.method() !== 'POST' || new URL(request.url()).origin !== origin.origin) return false;
            try { return Array.isArray(request.postDataJSON()?.components); } catch { return false; }
        };
        page.on('request', request => { if (isLivewireUpdate(request)) livewireRequests++; });
        page.on('requestfailed', request => { if (isLivewireUpdate(request)) failedRequests++; });
        page.on('response', response => { if (isLivewireUpdate(response.request()) && !response.ok()) failedRequests++; });
        for (let index = 0; index < searchSamples; index++) {
            const term = searchTerms[index % searchTerms.length];
            const before = livewireRequests;
            const beforeErrors = failedRequests;
            await page.evaluate(() => { window.discoveryLab.lastInput = null; });
            await input.fill(term);
            await page.waitForFunction(expected => {
                const results = document.querySelector('#event-results');
                return window.discoveryLab.lastInput !== null
                    && results?.dataset.searchQuery === expected
                    && !results.querySelector('[aria-busy="true"]')
                    && results.querySelectorAll('article').length > 0;
            }, term, { timeout: 10_000, polling: 'raf' });
            const elapsed = await page.evaluate(() => new Promise(resolve => {
                requestAnimationFrame(() => requestAnimationFrame(() => resolve(performance.now() - window.discoveryLab.lastInput)));
            }));
            const sample = { index, scenario: ['text', 'arabic', 'jawi'][index % searchTerms.length], elapsed_ms: elapsed,
                livewire_requests: livewireRequests - before, failed_requests: failedRequests - beforeErrors };
            report.searches.push(sample);
            if (!Number.isFinite(elapsed) || elapsed < 0 || sample.livewire_requests !== 1 || sample.failed_requests !== 0) {
                report.errors.push('Search ' + index + ': missing timing or request-budget violation');
            }
            await checkpoint();
        }
        report.search_p95_ms = percentile(report.searches.map(s => s.elapsed_ms), 0.95);
        report.search_excluded_origins = [...excluded].sort();
        if (report.search_p95_ms > 600) report.errors.push('Search completion p95 exceeds 600ms');
    } finally {
        await context.close();
    }
} catch (error) {
    report.errors.push(String(error));
} finally {
    await browser.close();
    report.accepted = report.errors.length === 0
        && report.searches.length === searchSamples
        && routes.every(path => report.routes[path]?.samples.length === navigationSamples);
    await checkpoint();
}
if (!report.accepted) process.exitCode = 1;
