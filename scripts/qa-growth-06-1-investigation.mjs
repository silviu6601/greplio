import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const projectRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const outDir = path.resolve(process.argv[2] || '/tmp/growth-06-1-investigation');
const shotDir = path.join(outDir, 'screenshots');
fs.mkdirSync(shotDir, { recursive: true });

function loadDevEnv() {
    const values = {};
    for (const rawLine of fs.readFileSync(path.join(projectRoot, '.env.playwright'), 'utf8').split(/\r?\n/)) {
        const line = rawLine.trim();
        const equals = line.indexOf('=');
        if (line && !line.startsWith('#') && equals > 0) {
            values[line.slice(0, equals).trim()] = line.slice(equals + 1).trim();
        }
    }

    return values;
}

const env = loadDevEnv();
const baseUrl = env.DEV_BASE_URL;
const locationId = 106;
const tenant = env.DEV_TENANT_UUID;
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, locale: 'en-US' });
const page = await context.newPage();
const consoleErrors = [];
const pageErrors = [];
const failedRequests = [];

page.on('console', (message) => {
    if (message.type() === 'error') consoleErrors.push({ url: page.url(), text: message.text() });
});
page.on('pageerror', (error) => pageErrors.push({ url: page.url(), text: error.message }));
page.on('requestfailed', (request) => failedRequests.push({
    url: page.url(),
    failed_url: request.url(),
    error: request.failure()?.errorText ?? null,
}));

await page.goto(`${baseUrl}/login`, { waitUntil: 'domcontentloaded', timeout: 30_000 });
await page.locator('input[name="email"]').first().fill(env.DEV_EMAIL);
await page.locator('input[name="password"]').first().fill(env.DEV_PASSWORD);
await Promise.all([
    page.waitForURL('**/dashboard/**', { timeout: 25_000 }).catch(() => {}),
    page.locator('form').first().locator('button[type="submit"]').first().click(),
]);
await page.waitForLoadState('networkidle').catch(() => {});

const base = `/dashboard/${tenant}/locations/${locationId}`;
const screens = [
    ['overview', '/overview'],
    ['posts-calendar', '/content'],
    ['business-twin', '/business-twin'],
    ['services', '/services'],
    ['keywords', '/keywords'],
    ['competitors', '/competitors'],
    ['opportunities', '/opportunities'],
];

const records = [];
for (const [slug, route] of screens) {
    const response = await page.goto(`${baseUrl}${base}${route}`, { waitUntil: 'domcontentloaded', timeout: 30_000 });
    await page.waitForLoadState('networkidle').catch(() => {});
    await page.waitForTimeout(500);
    const text = (await page.locator('main').innerText().catch(() => page.locator('body').innerText())).trim();
    const record = {
        slug,
        path: new URL(page.url()).pathname,
        status: response?.status() ?? 0,
        text,
        viewports: [],
    };

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 1000 });
        await page.waitForTimeout(300);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
        const filename = `${slug}-${width}.png`;
        await page.screenshot({ path: path.join(shotDir, filename), fullPage: false });
        record.viewports.push({ width, overflow, screenshot: `screenshots/${filename}` });
    }
    records.push(record);
}

fs.writeFileSync(path.join(outDir, 'investigation.json'), JSON.stringify({
    generated_at: new Date().toISOString(),
    requested_revision: process.env.TESTED_SHA || null,
    location_id: locationId,
    records,
    console_errors: consoleErrors,
    page_errors: pageErrors,
    failed_requests: failedRequests,
}, null, 2) + '\n');

console.log(`Investigation captured ${records.length} screens; ${consoleErrors.length} console errors, ${pageErrors.length} page errors, ${failedRequests.length} failed requests.`);
await browser.close();
