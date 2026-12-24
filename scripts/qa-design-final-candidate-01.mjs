#!/usr/bin/env node
// Browser QA, screenshots and baseline comparison for FINAL-CANDIDATE-01.
import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const dir = path.resolve('public/design-final-candidate-01-vlad-growth-report');
const file = `file://${dir}/index.html`;
const base = `file://${path.resolve('public/design-v2-2-3-vlad-growth-report/index.html')}`;
fs.mkdirSync(`${dir}/screenshots`, { recursive: true });
const results = [];
const check = (id, pass, observed) => results.push({ id, pass: Boolean(pass), observed });
const browser = await chromium.launch();

for (const [width, height] of [[1440, 900], [768, 1024], [390, 844], [320, 640]]) {
    const page = await browser.newPage({ viewport: { width, height } });
    const errors = [];
    const external = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
    page.on('request', (r) => /^https?:/.test(r.url()) && external.push(r.url()));
    await page.goto(file);
    const w = `@${width}`;
    await page.screenshot({ path: `${dir}/screenshots/${width}.png` });
    await page.screenshot({ path: `${dir}/screenshots/${width}-full.png`, fullPage: true });
    const cta = await page.locator('a[href="#growth-actions"]').boundingBox();
    check(`early-cta${w}`, cta && cta.y >= 0 && cta.y + cta.height <= height, `bottom ${Math.round(cta.y + cta.height)}px of ${height}px`);
    check(`grid-open-by-default${w}`, (await page.locator('#coordinate-map').isVisible()) && (await page.locator('.map-point').count()) === 100, `${await page.locator('.map-point').count()} markers on load`);
    const h1 = (await page.textContent('h1')).trim();
    check(`hero-headline${w}`, h1 === 'Customers near you often see other handymen first. Here are three changes to help more customers find and choose you.' && (await page.locator('.hero-supporting').count()) === 0, h1);
    const shot = (selector, name) => page.locator(selector).screenshot({ path: `${dir}/screenshots/${name}-${width}.png`, style: '.masthead { position: static }' });
    const otherSections = () => page.evaluate(() => [...document.querySelectorAll('main section')].slice(1).map((s) => s.outerHTML).join(''));
    await page.goto(file);
    const current = await otherSections();
    await page.goto(`file://${dir}/before-section1-refinement.html`);
    const before = await otherSections();
    await page.goto(file);
    check(`sections-2-7-unchanged${w}`, current === before && current.length > 1000, `${current.length} vs ${before.length} characters`);
    await shot('#growth-summary', 'section1');
    const first = await page.evaluate(() => {
        const hero = document.getElementById('growth-summary');
        const order = ['.business-identity', '.listing-check', 'h1', '.opening-panel', '.opportunity-card', '#growth-priorities'].map((q) => hero.querySelector(q));
        return {
            ordered: order.every((e, i) => e && (i === 0 || order[i - 1].compareDocumentPosition(e) & Node.DOCUMENT_POSITION_FOLLOWING)),
            listings: [...hero.querySelectorAll('.listing-check li')].map((e) => e.textContent),
            contact: hero.querySelector('.listing-check a').getAttribute('href'),
            searches: [...hero.querySelectorAll('.visibility-card')].map((c) => [c.querySelector('h3').textContent, c.querySelector('.visibility-head p strong').textContent, [...c.querySelectorAll('.visibility-breakdown strong')].map((e) => e.textContent).join('/'), Boolean(c.querySelector('.visibility-meaning'))]),
            links: [...hero.querySelectorAll('.priority-list a')].map((a) => a.getAttribute('href')),
            oldNote: hero.querySelectorAll('.discovery-note').length,
        };
    });
    check(`section1-order${w}`, first.ordered && first.oldNote === 0, 'identity, listing check, headline, searches, opportunity, priorities');
    check(`listing-comparison${w}`, first.listings.length === 2 && /72nd.*1 review.*16 of 100/.test(first.listings[0]) && /98th.*68 reviews.*81 of 100/.test(first.listings[1]) && first.contact === '#move-contact', first.listings.join(' | '));
    check(`three-searches${w}`, first.searches.map((x) => x[2]).join() === '16/56/23/5,0/5/7/88,0/0/0/100' && first.searches.every((x) => x[3]), JSON.stringify(first.searches.map((x) => x.slice(0, 3))));
    check(`opportunity-links${w}`, first.links.join() === '#move-contact,#move-services,#move-reviews', first.links.join());
    check(`accordions-closed-by-default${w}`, (await page.locator('#measurement-details[open], #management-details[open]').count()) === 0, 'both closed');
    await shot('#monthly-management', 'section6');
    await shot('#get-started', 'section7');
    for (const id of ['measurement-details', 'management-details']) {
        const summary = page.locator(`#${id} > summary`);
        await summary.focus();
        await page.keyboard.press('Enter');
        const opened = await page.locator(`#${id}`).evaluate((e) => e.open);
        const spill = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        check(`${id}-opens-by-keyboard${w}`, opened && spill <= 0, `open ${opened}, overflow ${spill}px`);
    }
    await page.evaluate(() => document.activeElement.blur());
    await shot('#management-details', 'management-table');
    const table = await page.evaluate(() => ({ rows: document.querySelectorAll('.management-table tbody tr').length, columns: [...document.querySelectorAll('.management-table th')].map((c) => c.textContent) }));
    check(`fourteen-capabilities${w}`, table.rows === 14 && table.columns.join('|') === 'What Greplio does|Availability|How you can see the value', `${table.rows} rows`);
    for (const id of ['measurement-details', 'management-details']) {
        await page.locator(`#${id} > summary`).click();
    }
    const cv = await page.evaluate(() => {
        const rgb = (c) => c.match(/[\d.]+/g).slice(0, 3).map(Number);
        const lum = (c) => rgb(c).map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((t, v, i) => t + v * [0.2126, 0.7152, 0.0722][i], 0);
        const ratio = (a, b) => (Math.max(lum(a), lum(b)) + 0.05) / (Math.min(lum(a), lum(b)) + 0.05);
        const panel = document.querySelector('.conversion');
        const ground = getComputedStyle(panel).backgroundColor;
        const contrasts = [...panel.querySelectorAll('h2, h3, strong, a, summary, .conversion-lede, .conversion-kicker, .benefit p, .closing p')].map((e) => {
            const style = getComputedStyle(e);
            return ratio(style.color, style.backgroundColor === 'rgba(0, 0, 0, 0)' ? ground : style.backgroundColor);
        });
        const lefts = [...panel.querySelectorAll('.benefit')].map((e) => Math.round(e.getBoundingClientRect().left));
        return {
            minContrast: Math.min(...contrasts),
            titles: [...panel.querySelectorAll('.benefit h3')].map((e) => e.textContent),
            singleColumn: new Set(lefts).size === 1,
            icons: panel.querySelectorAll('.benefit svg[aria-hidden="true"]').length,
            buttons: [...panel.querySelectorAll('.btn')].map((e) => [e.textContent, e.getAttribute('href').split('?')[0], Math.round(e.getBoundingClientRect().height)]),
            offers: document.body.innerText.match(/the planned ai manager/gi).length,
            unavailable: document.body.innerText.match(/not available for purchase/gi).length,
        };
    });
    const benefitOrder = ['Help more customers find your business', 'Build trust with more genuine reviews', 'Stay competitive in your local area', 'Show customers everything you offer', 'Make it easy for customers to reach you', 'Give customers more reasons to choose you', 'Understand what is improving'];
    check(`seven-benefits-in-order${w}`, cv.titles.join('|') === benefitOrder.join('|') && cv.icons === 7 && cv.singleColumn, `${cv.titles.length} benefits, ${cv.icons} icons, single column ${cv.singleColumn}`);
    check(`one-pricing-block${w}`, cv.offers === 1 && cv.unavailable === 1, `${cv.offers} offer, ${cv.unavailable} availability note`);
    check(`conversion-contrast${w}`, cv.minContrast >= 4.5, cv.minContrast.toFixed(2));
    check(`conversion-destinations${w}`, cv.buttons[0][1] === 'https://dev.greplio.com/register' && cv.buttons[1][1] === 'mailto:' && cv.buttons.every((x) => x[2] >= 48), JSON.stringify(cv.buttons));
    check(`none-preselected${w}`, (await page.locator('#service-questionnaire input:checked').count()) === 0, '0 checked');

    await page.locator('#coordinate-details > summary').focus();
    await page.keyboard.press('Enter');
    const collapsed = !(await page.locator('#coordinate-map').isVisible());
    await page.keyboard.press('Enter');
    check(`grid-collapses-and-reopens-by-keyboard${w}`, collapsed && (await page.locator('#coordinate-map').isVisible()), 'Enter twice on summary');
    const expected = { 'handyman plumber': ['16', '56', '23', '5', '0', 95], 'handyman services': ['0', '5', '7', '88', '0', 12], 'handyman rates': ['0', '0', '0', '100', '0', 0] };
    for (const [keyword, want] of Object.entries(expected)) {
        await page.click(`[data-keyword="${keyword}"]`);
        const got = await page.evaluate(() => ['top3', 'top10', 'top20', 'none', 'unavailable'].map((k) => document.getElementById(`stat-${k}`).textContent));
        const labels = await page.locator('#map-points text').allTextContents();
        check(`map ${keyword}${w}`, got.join() === want.slice(0, 5).join() && labels.length === want[5] && !labels.includes('0'), `${got.join('/')} ; ${labels.length} numbered, zero labels: ${labels.filter((l) => l === '0').length}`);
    }
    await page.click('[data-keyword="handyman plumber"]');
    const covered = await page.evaluate(() => {
        const label = document.querySelector('.map-extent').getBoundingClientRect();
        return [...document.querySelectorAll('.map-point')].filter((p) => {
            const r = p.getBoundingClientRect();
            return r.left < label.right && r.right > label.left && r.top < label.bottom && r.bottom > label.top;
        }).length;
    });
    check(`no-point-hidden-by-label${w}`, covered === 0, `${covered} covered`);
    await page.locator('#coordinate-details').screenshot({ path: `${dir}/screenshots/${width}-grid-open.png`, style: '.masthead { position: static }' });

    for (const [revenue, cost, jobs] of [['150', '50', '1'], ['80', '50', '4'], ['149', '50', '1'], ['148', '50', '2'], ['50', '50', '—'], ['40', '50', '—'], ['', '50', '—'], ['100', '-1', '—']]) {
        await page.fill('#job-revenue', revenue);
        await page.fill('#direct-cost', cost);
        const got = (await page.textContent('#break-even-jobs')).trim();
        check(`calculator ${revenue || 'empty'}-${cost}${w}`, got === jobs, got);
    }

    const text = async (id) => (await page.textContent(`#${id}`)).trim();
    await page.check('#service-options input[value="Plumbing"]');
    await page.check('#other-service-toggle');
    await page.fill('#other-service-name', 'Drywall repair');
    const description = await text('prepared-description');
    check(`description-selected-only${w}`, description === 'Vlad Can Fix Anything NYC offers these services: Plumbing and Drywall repair. Get in touch to ask about your job.', description);
    const chips = await page.locator('#prepared-services-preview .service-chip').allTextContents();
    check(`services-draft-synced${w}`, chips.join('|') === 'Plumbing|Drywall repair (owner-provided)', chips.join('|'));
    check(`services-count-synced${w}`, (await text('prepared-services-count')).startsWith('2 confirmed services'), await text('prepared-services-count'));
    await page.locator('#prepared-work .prepared-grid').screenshot({ path: `${dir}/screenshots/${width}-drafts-after-selection.png`, style: '.masthead { position: static }' });
    await page.uncheck('#service-options input[value="Plumbing"]');
    await page.uncheck('#other-service-toggle');
    check(`drafts-reset${w}`, (await text('prepared-description')).startsWith('Select at least one service'), 'empty state restored');

    const order = await page.evaluate(() => [[...document.querySelectorAll('.priority-list a')].map((a) => a.getAttribute('href').slice(1)), [...document.querySelectorAll('.growth-action')].map((a) => a.id), [...document.querySelectorAll('.priority-copy strong')].map((s) => s.textContent.replace(/\.$/, '')), [...document.querySelectorAll('.growth-action h3')].map((h) => h.textContent), [...document.querySelectorAll('.action-number')].map((n) => n.textContent)]);
    check(`action-order${w}`, order[0].join() === order[1].join() && order[2].join() === order[3].join() && order[4].join() === '1,2,3', order[3].join(' / '));
    const broken = await page.evaluate(() => [...document.querySelectorAll('a[href^="#"]')].filter((a) => !document.getElementById(a.getAttribute('href').slice(1))).map((a) => a.getAttribute('href')));
    check(`anchors${w}`, broken.length === 0, broken.join() || 'all resolve');
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(`no-horizontal-overflow${w}`, overflow <= 0, `${overflow}px`);
    check(`no-errors-or-external-requests${w}`, errors.length === 0 && external.length === 0, [...errors, ...external].join() || 'none');
    await page.close();
}

// Nothing approved in V2.2.3 may disappear.
const inventory = async (url) => {
    const page = await browser.newPage();
    await page.goto(url);
    const data = await page.evaluate(() => ({
        sections: [...document.querySelectorAll('main section')].map((s) => s.id),
        headings: [...document.querySelectorAll('h1,h2,h3')].map((h) => h.textContent.trim()),
        ids: [...document.querySelectorAll('[id]')].map((e) => e.id),
        inputs: document.querySelectorAll('input').length,
        buttons: document.querySelectorAll('button').length,
        tables: document.querySelectorAll('table').length,
        competitors: [...document.querySelectorAll('.comparison-table tbody tr')].map((r) => r.querySelector('td').textContent.trim().replace(/\s+/g, ' ')),
        lines: document.body.textContent.split('\n').map((l) => l.trim()).filter((l) => l && !l.startsWith('const ')),
    }));
    await page.close();
    return data;
};
const [a, b] = [await inventory(base), await inventory(file)];
const missing = (k) => a[k].filter((x) => !b[k].includes(x));
check('sections-preserved', a.sections.join() === b.sections.join(), b.sections.join());
check('element-ids-preserved', missing('ids').length === 0, missing('ids').join() || 'all present');
check('controls-preserved', a.inputs === b.inputs && a.buttons === b.buttons, `${b.inputs} inputs, ${b.buttons} buttons`);
check('competitors-unchanged', a.competitors.join() === b.competitors.join(), b.competitors.join(' | '));
await browser.close();

const failed = results.filter((r) => !r.pass);
fs.writeFileSync(`${dir}/qa.json`, JSON.stringify({ checks: results.length, failed: failed.length, tables: [a.tables, b.tables], headingsNotInCandidate: missing('headings'), baselineTextChanged: missing('lines'), results }, null, 2));
console.log(`${results.length} checks, ${failed.length} failed`, failed, missing('headings'), missing('lines'));
process.exitCode = failed.length ? 1 : 0;
