#!/usr/bin/env node
// Browser acceptance for the six FINAL-CANDIDATE-02.3.1 reports. Local files unless BASE is set.
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const DIR = 'public/design-final-candidate-02-3-1';
const BASE = process.env.BASE || 'file://' + path.resolve(DIR) + '/';
const ORDER = ['identity', 'categories', 'keywords', 'services', 'description', 'reviews', 'phone', 'address', 'service_areas', 'hours', 'website', 'photos', 'posts', 'products', 'booking', 'attributes', 'social', 'category_features', 'integrity'];
const REPORTS = { handyman: 'index.html', plumber: 'plumber.html', dental: 'dental.html', restaurant: 'restaurant.html', retail: 'retail.html', hotel: 'hotel.html' };
const results = [];
const check = (report, width, name, ok, detail = '') => results.push({ report, width, name, ok: !!ok, detail: ok ? '' : String(detail).slice(0, 200) });
fs.mkdirSync(`${DIR}/screenshots`, { recursive: true });

const browser = await chromium.launch();
for (const [type, file] of Object.entries(REPORTS)) {
    for (const width of [1440, 768, 390, 320]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        const errors = [];
        page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
        page.on('pageerror', (e) => errors.push(e.message));
        await page.goto(BASE + file, { waitUntil: 'load' });
        const t = (name, ok, detail) => check(type, width, name, ok, detail);
        const rows = await page.$$eval('.ps-table tbody tr', (trs) => trs.map((r) => ({ key: r.dataset.category, number: r.querySelector('.ps-num')?.textContent, cells: r.children.length, text: [...r.children].map((c) => c.innerText.trim()) })));
        t('19 rows in permanent order', JSON.stringify(rows.map((r) => r.key)) === JSON.stringify(ORDER), rows.map((r) => r.key));
        t('numbered 1 to 19', rows.every((r, i) => r.number === `${i + 1}.`), rows.map((r) => r.number));
        t('five columns, none empty', rows.every((r) => r.cells === 5 && r.text.every((x) => x.length > 2)), JSON.stringify(rows.find((r) => r.cells !== 5 || r.text.some((x) => x.length <= 2))));
        t('five headers', (await page.$$('.ps-table thead th')).length === 5);
        t('no horizontal overflow', (await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)) <= 0);
        t('table cells not clipped', await page.$$eval('.ps-table tbody td, .ps-table tbody th', (c) => c.every((x) => x.scrollWidth <= x.clientWidth + 1)));
        const hero = await page.$eval('#growth-summary h1', (h) => ({ w: h.getBoundingClientRect().width, c: h.closest('.container').clientWidth - parseFloat(getComputedStyle(h.closest('.container')).paddingLeft) * 2 }));
        t('headline uses the full width', hero.w >= hero.c - 2, JSON.stringify(hero));
        const kickers = await page.$$eval('.kicker', (k) => k.map((x) => parseInt(x.textContent, 10)).filter(Boolean));
        t('sections numbered in sequence', kickers.length === 9 && kickers.every((n, i) => n === i + 1), kickers);
        const found = Object.fromEntries(rows.map((r) => [r.key, r.text[2]]));
        t('no contradictory post finding', !(/newest visible post|recent post|posts offer/.test(found.posts) && /No posts were returned/.test(found.posts)), found.posts);
        t('no score without a finding', !rows.some((r) => /\d%/.test(r.text[1].split('\n')[0]) && r.text[2].startsWith('Nothing could be verified')));
        t('three priorities', (await page.$$('.priority-list li')).length === 3 && (await page.$$('#growth-actions > article')).length === 3);
        const dead = await page.$$eval('a[href^="#"]', (a) => a.map((x) => x.getAttribute('href')).filter((h) => h.length > 1 && !document.querySelector(h)));
        t('in-page links resolve', dead.length === 0, dead);
        const visible = await page.evaluate(() => document.body.innerText);
        const leak = visible.match(/dataforseo|deepseek|openai|chatgpt|anthropic|prompt id|estimated cost|execution id|website\.p\d|reviews\.r\d|listing\.\w+_?/i);
        t('no internal wording', !leak, leak?.[0]);
        // Interactions
        const buttons = await page.$$('[data-keyword]');
        t('grid expanded with 100 points', await page.$eval('#coordinate-details', (d) => d.open) && (await page.$$('#map-points > g')).length === 100);
        for (const button of buttons) {
            await button.click();
            const sum = await page.$$eval('[id^="stat-"]', (s) => s.reduce((n, x) => n + Number(x.textContent), 0));
            t(`grid keyword ${await button.getAttribute('data-keyword')}`, sum === 100 && (await button.getAttribute('aria-pressed')) === 'true', sum);
        }
        if (await page.$('#service-questionnaire')) {
            const first = await page.$('#service-options input');
            if (first) await first.check();
            await page.check('#other-service-toggle');
            await page.fill('#other-service-name', 'Test service');
            const state = await page.evaluate(() => [document.getElementById('prepared-services-preview')?.innerText, document.getElementById('prepared-description')?.innerText]);
            t('selections reach both drafts', state[0]?.includes('Test service') && state[1]?.includes('Test service'), JSON.stringify(state));
        }
        await page.fill('#job-revenue', '100');
        await page.fill('#direct-cost', '60');
        t('calculator', (await page.textContent('#break-even-jobs')) === '3');
        t('CTA', (await page.getAttribute('.conversion .btn-on-dark', 'href')) === 'https://dev.greplio.com/register');
        t('no console errors', errors.length === 0, errors.join(' | '));
        if (width === 1440 || width === 390) {
            await page.reload({ waitUntil: 'load' });
            await page.evaluate(() => scrollTo({ top: 0, behavior: 'instant' }));
            await page.screenshot({ path: `${DIR}/screenshots/${type}-${width}.png` });
            await page.screenshot({ path: `${DIR}/screenshots/${type}-${width}-full.png`, fullPage: true });
            if (type === 'handyman' && width === 1440) {
                await page.addStyleTag({ content: '.masthead{position:static!important}' });
                await (await page.$('.ps-table-card')).screenshot({ path: `${DIR}/screenshots/handyman-table-1440.png` });
                await (await page.$('.hero-top')).screenshot({ path: `${DIR}/screenshots/handyman-hero-1440.png` });
            }
        }
        await page.close();
    }
}
// The final conversion section must render exactly as in 02.2.
for (const width of [1440, 390]) {
    const shots = [];
    for (const url of [`file://${path.resolve('public/design-final-candidate-02-2-vlad-growth-report/index.html')}`, `file://${path.resolve(DIR, 'index.html')}`]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.goto(url);
        shots.push(await page.$eval('#get-started', (s) => s.innerText + s.getBoundingClientRect().height));
        await page.close();
    }
    check('handyman', width, 'final conversion section unchanged', shots[0] === shots[1]);
}
// Public evidence pages: no provider, model or instruction wording, and no horizontal overflow on a phone.
for (const file of fs.readdirSync(DIR).filter((f) => f.endsWith('.html') && !Object.values(REPORTS).includes(f))) {
    const page = await browser.newPage({ viewport: { width: 390, height: 900 } });
    await page.goto(BASE + file);
    const text = await page.evaluate(() => document.body.innerText);
    check(file, 390, 'no internal wording', !/dataforseo|deepseek|openai|chatgpt|anthropic/i.test(text), text.match(/dataforseo|deepseek|openai|chatgpt|anthropic/i)?.[0]);
    check(file, 390, 'no horizontal overflow', (await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)) <= 0);
    await page.close();
}
await browser.close();
const failed = results.filter((r) => !r.ok);
fs.writeFileSync(`${DIR}/qa.json`, JSON.stringify({ generated_at: new Date().toISOString(), checks: results.length, failed: failed.length, results }, null, 1));
console.log(`${results.length} checks, ${failed.length} failed`);
for (const f of failed.slice(0, 25)) console.log(f.report, f.width, f.name, f.detail);
