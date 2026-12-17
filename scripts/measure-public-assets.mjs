import { chromium } from 'playwright';
import { gzipSync } from 'node:zlib';
import { mkdir, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';

const [baseUrl, output] = process.argv.slice(2);
const origin = new URL(baseUrl);
if (!['http:', 'https:'].includes(origin.protocol) || origin.hostname !== '127.0.0.1' || origin.username || origin.password || origin.pathname !== '/' || origin.search || origin.hash || !output || process.env.APP_ENV !== 'testing') {
    throw new Error('Use an explicit loopback origin and output path with APP_ENV=testing.');
}

const routes = ['/', '/majlis', '/institusi', '/penceramah', '/rujukan', '/tempat'];
const browser = await chromium.launch();
const report = { revision: process.env.GITHUB_SHA ?? null, browser: browser.version(), mode: 'isolated guest navigation; same-origin GET requests only', routes: [] };

function sizes(body) {
    return { decoded_bytes: body.length, gzip_bytes: gzipSync(body, { level: 9 }).length };
}

try {
    for (const path of routes) {
        const context = await browser.newContext({ serviceWorkers: 'block' });
        try {
            const page = await context.newPage();
            const excluded = new Set();
            const assets = new Map();
            const pending = [];
            const failures = [];
            await page.route('**/*', async route => {
                const request = route.request();
                const url = new URL(request.url());
                if (url.origin !== origin.origin || request.method() !== 'GET') {
                    excluded.add(url.origin === origin.origin ? 'non-GET same-origin request' : url.origin);
                    await route.abort();
                } else {
                    await route.continue();
                }
            });
            page.on('response', response => {
                const type = response.request().resourceType();
                const url = new URL(response.url());
                if (url.origin !== origin.origin || !['script', 'stylesheet'].includes(type)) return;
                const task = (async () => {
                    if (!response.ok()) {
                        if (response.status() >= 400) failures.push({ path: url.pathname, status: response.status() });
                        return;
                    }
                    try {
                        const body = await response.body();
                        assets.set(url.href, { path: url.pathname, type, ...sizes(body) });
                    } catch {
                        failures.push({ path: url.pathname, status: 'body unavailable' });
                    }
                })();
                pending.push(task);
            });
            const response = await page.goto(new URL(path, origin).href, { waitUntil: 'load', timeout: 60_000 });
            if (!response?.ok() || new URL(page.url()).pathname !== path) {
                throw new Error('Public route failed or redirected: ' + path);
            }
            const html = await response.body();
            const inline = await page.evaluate(() => {
                const bytes = value => new TextEncoder().encode(value).length;
                const sum = values => values.reduce((total, value) => total + bytes(value), 0);
                return {
                    script_bytes: sum(Array.from(document.querySelectorAll('script:not([src])'), node => node.textContent ?? '')),
                    style_bytes: sum(Array.from(document.querySelectorAll('style'), node => node.textContent ?? '')),
                    livewire_snapshot_bytes: sum(Array.from(document.querySelectorAll('[wire\\:snapshot]'), node => node.getAttribute('wire:snapshot') ?? '')),
                };
            });
            await Promise.all(pending);
            const resources = Array.from(assets.values()).sort((a, b) => a.path.localeCompare(b.path));
            const totals = Object.fromEntries(['script', 'stylesheet'].map(type => [
                type,
                resources.filter(asset => asset.type === type).reduce((total, asset) => ({
                    decoded_bytes: total.decoded_bytes + asset.decoded_bytes,
                    gzip_bytes: total.gzip_bytes + asset.gzip_bytes,
                }), { decoded_bytes: 0, gzip_bytes: 0 }),
            ]));
            report.routes.push({ path, html: sizes(html), inline, totals, resources, excluded_origins_or_requests: Array.from(excluded).sort(), failures });
        } finally {
            await context.close();
        }
    }
} finally {
    await browser.close();
    await mkdir(dirname(output), { recursive: true });
    await writeFile(output, JSON.stringify(report, null, 2) + '\n');
}
if (report.routes.some(route => route.failures.length > 0)) process.exitCode = 1;
