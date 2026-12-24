#!/usr/bin/env node
// Builds the owner comparison pack. Usage: node scripts/package-report-design-review.mjs <dir with Package 1 renders>
import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';

const renders = process.argv[2];
const pub = path.resolve('public');
const out = path.join(pub, 'report-design-review');
const shots = path.join(out, 'screenshots');
fs.mkdirSync(shots, { recursive: true });

const manifest = JSON.parse(fs.readFileSync(path.join(pub, 'build/manifest.json'), 'utf8'));
const standalone = (html) => {
    const href = html.match(/<link rel="stylesheet" href="[^"]*\/build\/(assets\/app-[^"]+\.css)"[^>]*>/);
    if (!href || !Object.values(manifest).some((e) => e.file === href[1])) throw new Error('built stylesheet not found');
    const css = fs.readFileSync(path.join(pub, 'build', href[1]), 'utf8');
    return html
        .replace(href[0], () => `<style>${css}</style>`)
        .replace(/<link rel="(preload|shortcut icon)"[^>]*>/g, '')
        .replace(/<meta name="csrf-token"[^>]*>/g, '');
};

const files = {
    'package-1': standalone(fs.readFileSync(path.join(renders, 'p1-same-data.html'), 'utf8')),
    'v2-2-3': fs.readFileSync(path.join(pub, 'design-v2-2-3-vlad-growth-report/index.html'), 'utf8'),
    'package-1-application-run': standalone(fs.readFileSync(path.join(renders, 'p1-original.html'), 'utf8')),
    'package-1-before-fixes': standalone(fs.readFileSync(path.join(renders, 'p1-original-before-fix.html'), 'utf8')),
};
for (const [name, html] of Object.entries(files)) fs.writeFileSync(path.join(out, `${name}.html`), html);

const browser = await chromium.launch();
const qa = {};
for (const name of ['package-1', 'v2-2-3']) {
    for (const [label, width, height] of [['desktop-1440', 1440, 900], ['mobile-390', 390, 844]]) {
        const page = await browser.newPage({ viewport: { width, height } });
        const errors = [];
        const external = [];
        page.on('pageerror', (e) => errors.push(e.message));
        page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
        page.on('request', (r) => /^https?:/.test(r.url()) && external.push(r.url()));
        await page.goto(`file://${out}/${name}.html`);
        await page.screenshot({ path: `${shots}/${name}-${label}.png` });
        await page.screenshot({ path: `${shots}/${name}-${label}-full.png`, fullPage: true });
        await page.evaluate(() => document.querySelectorAll('details').forEach((d) => (d.open = true)));
        const r = { errors, external };
        r.overflowPx = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);

        const isV2 = name === 'v2-2-3';
        const buttons = page.locator(isV2 ? '.keyword-btn' : '[data-v3-keyword]');
        r.map = {};
        for (let i = 0; i < (await buttons.count()); i++) {
            await buttons.nth(i).click();
            const keyword = (await buttons.nth(i).innerText()).trim();
            r.map[keyword] = await page.evaluate((v2) => {
                if (v2) {
                    return Object.fromEntries(['top3', 'top10', 'top20', 'none', 'unavailable'].map((k) => [k, document.getElementById(`stat-${k}`).textContent.trim()]));
                }
                const count = (c) => document.querySelectorAll(`#v3-coordinate-map .${c}`).length;
                return { top3: count('rank-1-3'), top10: count('rank-4-10'), top20: count('rank-11-20'), none: count('rank-none') };
            }, isV2);
            if (i === 1) await page.locator(isV2 ? '#coordinate-map' : '#v3-coordinate-map').screenshot({ path: `${shots}/${name}-${label}-map.png` });
        }

        const prefix = isV2 ? '' : 'v3-';
        await page.fill(`#${prefix}job-revenue`, '80');
        await page.fill(`#${prefix}direct-cost`, '50');
        r.calculator80minus50 = (await page.locator(`#${prefix}break-even-jobs`).innerText()).trim();
        await page.fill(`#${prefix}direct-cost`, '90');
        r.calculatorCostAboveRevenue = (await page.locator(`#${prefix}break-even-jobs`).innerText()).trim();

        const boxes = page.locator(isV2 ? '#service-options input[type=checkbox]' : '.v3-service-input');
        r.serviceOptions = await boxes.count();
        if (r.serviceOptions >= 2) {
            await boxes.nth(0).check();
            await boxes.nth(1).check();
            r.serviceSummaryAfterTwo = (await page.locator(isV2 ? '#service-count' : '#v3-service-summary').innerText()).trim();
        }
        r.tables = await page.locator('table').count();
        qa[`${name}@${width}`] = r;
        await page.close();
    }
}
await browser.close();
fs.writeFileSync(path.join(out, 'qa.json'), JSON.stringify(qa, null, 2));

const sums = Object.keys(files).map((n) => `${createHash('sha256').update(fs.readFileSync(path.join(out, `${n}.html`))).digest('hex')}  ${n}.html`);
fs.writeFileSync(path.join(out, 'checksums.sha256'), sums.join('\n') + '\n');
console.log(JSON.stringify(qa));
