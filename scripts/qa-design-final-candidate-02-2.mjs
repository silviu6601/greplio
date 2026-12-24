#!/usr/bin/env node
// Browser QA, screenshots and baseline comparison for FINAL-CANDIDATE-02.2 (baseline: the published 02.1 page).
import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const dir = path.resolve('public/design-final-candidate-02-2-vlad-growth-report');
const file = `file://${dir}/index.html`;
const base = `file://${path.resolve('public/design-final-candidate-02-1-vlad-growth-report/index.html')}`;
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
    check(`grid-open-by-default${w}`, (await page.locator('#coordinate-map').isVisible()) && (await page.locator('.map-point').count()) === 100, `${await page.locator('.map-point').count()} markers on load`);
    const h1 = (await page.textContent('h1')).trim();
    check(`hero-headline${w}`, h1 === 'Customers near you often see other handymen first. Here are three changes to help more customers find and choose you.' && (await page.locator('.hero-supporting').count()) === 0, h1);
    const shot = (selector, name) => page.locator(selector).screenshot({ path: `${dir}/screenshots/${name}-${width}.png`, style: '.masthead { position: static }' });
    const section7 = () => page.evaluate(() => document.getElementById('get-started').outerHTML);
    await page.goto(file);
    const current = await section7();
    await page.goto(base);
    const before = await section7();
    await page.screenshot({ path: `${dir}/screenshots/before-${width}-full.png`, fullPage: true });
    await shot('#growth-summary', 'before-opening');
    await page.goto(file);
    check(`section7-unchanged${w}`, current === before.replaceAll('design-final-candidate-02-1-vlad', 'design-final-candidate-02-2-vlad') && current.length > 1000, `${current.length} vs ${before.length} characters`);
    await shot('#growth-summary', 'opening');
    await shot('#growth-summary .hero-top', 'hero');
    const layout = await page.evaluate(() => {
        const box = (q) => document.querySelector(q).getBoundingClientRect();
        const h1 = document.querySelector('#growth-title');
        const range = document.createRange();
        range.selectNodeContents(h1);
        const lines = [...range.getClientRects()];
        return {
            headline: box('#growth-title').width, card: box('#profile-score').width, table: box('.ps-table-card').width,
            left: Math.abs(box('#growth-title').left - box('#profile-score').left),
            longest: Math.max(...lines.map((l) => l.width)), lines: lines.length, breaks: h1.querySelectorAll('br').length,
            sections: [...document.querySelectorAll('.kicker')].map((k) => k.textContent.trim().match(/^(\d+) · /)?.[1]).filter(Boolean).map(Number),
            rows: [...document.querySelectorAll('.ps-table tbody .ps-num')].map((n) => n.textContent),
        };
    });
    check(`headline-full-width${w}`, Math.abs(layout.headline - layout.card) <= 1 && Math.abs(layout.headline - layout.table) <= 1 && layout.left <= 1 && layout.breaks === 0, `headline ${layout.headline}, card ${layout.card}, table ${layout.table}`);
    check(`headline-wraps-naturally${w}`, layout.longest >= layout.headline * 0.75, `${layout.lines} lines, longest ${Math.round(layout.longest)} of ${Math.round(layout.headline)}px`);
    check(`sections-numbered${w}`, layout.sections.join() === '1,2,3,4,5,6,7,8,9', layout.sections.join());
    check(`rows-numbered${w}`, layout.rows.join() === Array.from({ length: 11 }, (_, i) => `${i + 1}.`).join(), layout.rows.join(' '));
    await shot('#profile-score', 'score');
    await shot('.ps-table-card', 'score-table');
    const hero = await page.evaluate(() => {
        const h = document.getElementById('growth-summary');
        const order = ['.business-identity', 'h1', '#profile-score', '#growth-priorities', '.ps-table', '.opening-panel'].map((q) => h.querySelector(q));
        const lum = (c) => { const [r, g, b] = c.match(/\d+/g).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
        return {
            ordered: order.every((e, i) => e && (i === 0 || order[i - 1].compareDocumentPosition(e) & Node.DOCUMENT_POSITION_FOLLOWING)),
            identity: h.querySelector('.business-identity').textContent.replace(/\s+/g, ' ').trim(),
            headline: h.querySelector('h1').textContent.trim(),
            score: h.querySelector('#profile-score').textContent.replace(/\s+/g, ' ').trim(),
            removed: h.querySelectorAll('.listing-check, .opportunity-card, a.btn').length + (/254 W 98th/.test(h.textContent) ? 1 : 0),
            cells: [...h.querySelectorAll('.ps-table tbody tr')].map((r) => r.querySelectorAll('td').length),
            columns: [...h.querySelectorAll('.ps-table thead th')].map((e) => e.textContent),
            rows: [...h.querySelectorAll('.ps-table tbody tr')].map((r) => ({ key: r.dataset.category, value: r.querySelector('.ps-value').textContent, label: r.querySelector('.ps-label')?.textContent ?? '', bar: r.querySelector('.ps-bar i').style.width, color: getComputedStyle(r.querySelector('.ps-bar i')).backgroundColor, status: r.querySelector('td small').textContent, height: r.getBoundingClientRect().height })),
            stacked: getComputedStyle(h.querySelector('.ps-table tbody tr')).display === 'block',
            clipped: [...h.querySelectorAll('.ps-table tbody th, .ps-table td, .priority-copy, #profile-score *')].filter((e) => e.scrollWidth > e.clientWidth + 1 && getComputedStyle(e).display !== 'inline').length,
            contrast: Math.min(...[...h.querySelectorAll('.ps-value, .ps-label, .ps-status, .ps-table td, .ps-table small, .priority-copy em, .ps-also')].map((e) => 1.05 / (lum(getComputedStyle(e).color) + 0.05))),
            searches: [...h.querySelectorAll('.visibility-card')].map((c) => [c.querySelector('.visibility-head p').textContent.replace(/\s+/g, ' '), c.querySelector('.segmented-bar').getAttribute('aria-label')]),
            links: [...h.querySelectorAll('.priority-list a')].map((a) => a.getAttribute('href')),
            titles: [...h.querySelectorAll('.priority-copy strong')].map((a) => a.textContent),
        };
    });
    const evidence = JSON.parse(fs.readFileSync('storage/app/private/profile-score/a022-handyman.json'));
    const rgb = (hex) => `rgb(${[1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).join(', ')})`;
    const colorFor = (value, coverage) => value === null ? '#9CA3AF' : coverage < 100 && value >= 80 ? '#65A30D' : value >= 90 ? '#15803D' : value >= 80 ? '#65A30D' : value >= 70 ? '#EAB308' : value >= 60 ? '#F97316' : '#DC2626';
    const wrong = hero.rows.filter((r) => {
        const c = evidence.rows.find((x) => x.key === r.key);
        const value = c.score === null ? null : c.display;
        const text = c.status === 'not_applicable' ? 'Does not apply' : 'Needs verification';
        return r.value !== (value === null ? text : `${value}%`) || r.bar !== `${value ?? 0}%` || r.color !== rgb(colorFor(value, c.coverage)) || !r.status.startsWith(c.status === 'not_applicable' ? 'Not counted' : `${Math.floor(c.coverage + 0.5)}%`);
    });
    check(`section1-order${w}`, hero.ordered, 'identity, headline, score, opportunities, table, visibility');
    check(`identity-and-headline${w}`, hero.identity === 'V Vlad Can Fix Anything NYC 158 W 72nd St, New York, NY 10023 Observed December 23, 2026' && hero.headline === 'Customers near you often see other handymen first. Here are three changes to help more customers find and choose you.', hero.identity);
    check(`score-card${w}`, hero.score === `${evidence.overall.display}% Greplio Profile Optimization Score ${evidence.overall.display}% — ${evidence.overall.band.label} (preliminary) Public profile assessment. Preliminary: ${Math.floor(evidence.overall.coverage + 0.5)}% of applicable checks verified.`, hero.score);
    check(`intro-button-comparison-green-card-removed${w}`, hero.removed === 0, `${hero.removed} found`);
    check(`five-columns${w}`, hero.columns.join('|') === 'Evaluated element|Optimization score|What we found|Why it matters to customers|Recommended improvement', hero.columns.join('|'));
    check(`eleven-rows-match-evidence-and-colors${w}`, hero.rows.length === 11 && wrong.length === 0, wrong.map((r) => r.key).join() || hero.rows.map((r) => `${r.key} ${r.value} ${r.label}`).join(', '));
    const numbers = hero.rows.filter((r) => r.value.endsWith('%')).map((r) => parseInt(r.value, 10));
    check(`weakest-first-then-unverified${w}`, numbers.join() === [...numbers].sort((x, y) => x - y).join() && hero.rows.findIndex((r) => r.value === 'Needs verification') === numbers.length && hero.rows.at(-1).key === 'products', hero.rows.map((r) => r.value).join());
    check(`no-misleading-excellent${w}`, hero.rows.every((r) => r.label !== 'Excellent' || r.status === 'All checks verified'), hero.rows.map((r) => r.label).join());
    check(`every-row-keeps-five-elements${w}`, hero.cells.every((n) => n === 4), hero.cells.join());
    check(`table-layout${w}`, hero.stacked === (width <= 860), `stacked ${hero.stacked}`);
    check(`nothing-clipped${w}`, hero.clipped === 0, `${hero.clipped} clipped`);
    check(`text-contrast${w}`, hero.contrast >= 4.5, hero.contrast.toFixed(2));
    check(`three-searches${w}`, hero.searches.length === 3 && /95 of 100.*16 in the top three/.test(hero.searches[0][0]) && /12 of 100/.test(hero.searches[1][0]) && /0 of 100/.test(hero.searches[2][0]) && /16 positions 1 to 3/.test(hero.searches[0][1]), hero.searches.map((x) => x[0]).join(' | '));
    check(`opportunities${w}`, hero.links.join() === '#move-reviews,#move-contact,#move-services' && hero.titles.length === 3, hero.titles.join(' | '));
    const meta = (await page.content()).match(/deepseek|openai|gpt-|dataforseo|prompt[_ ]?id|execution[_ ]?id|estimated[_ ]cost|token/gi);
    check(`no-internal-metadata${w}`, !meta, meta?.join() ?? 'none');
    for (const id of ['score-prepared', 'score-method', 'score-breakdown']) {
        await page.locator(`#${id} > summary`).focus();
        const closed = !(await page.locator(`#${id}`).evaluate((d) => d.open));
        await page.keyboard.press('Enter');
        const opened = await page.locator(`#${id}`).evaluate((d) => d.open);
        const spill = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        check(`${id}-keyboard${w}`, closed && opened && spill <= 0, `closed first ${closed}, open ${opened}, overflow ${spill}px`);
    }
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
    check(`action-order${w}`, order[0].join() === order[1].join() && order[4].join() === '1,2,3', order[3].join(' / '));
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
for (const name of ['photo-evidence', 'posts-evidence', 'services-evidence', 'products-evidence', 'factual-verification', 'assessment-standard', 'check-registry', 'scoring-specification', 'source-matrix', 'research-sources', 'cross-business', 'ai-tasks', 'review']) {
    for (const width of [1440, 768, 390, 320]) {
        const sheet = await browser.newPage({ viewport: { width, height: 900 } });
        const errors = [];
        sheet.on('pageerror', (error) => errors.push(error.message));
        await sheet.goto(`file://${dir}/${name}.html`);
        const spill = await sheet.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
        const meta = (await sheet.content()).match(/deepseek|openai|gpt-|dataforseo|prompt[_ ]?id|execution[_ ]?id|estimated[_ ]cost/gi);
        check(`${name}@${width}`, spill <= 0 && !meta && errors.length === 0, `overflow ${spill}px, internal terms ${meta?.join() ?? 'none'}`);
        await sheet.close();
    }
}
check('element-ids-preserved', missing('ids').every((id) => id === 'ps-title'), missing('ids').join() || 'all present');
check('controls-preserved', a.inputs === b.inputs && a.buttons === b.buttons, `${b.inputs} inputs, ${b.buttons} buttons`);
check('competitors-unchanged', a.competitors.join() === b.competitors.join(), b.competitors.join(' | '));
await browser.close();

const failed = results.filter((r) => !r.pass);
fs.writeFileSync(`${dir}/qa.json`, JSON.stringify({ checks: results.length, failed: failed.length, tables: [a.tables, b.tables], headingsNotInCandidate: missing('headings'), baselineTextChanged: missing('lines'), results }, null, 2));
console.log(`${results.length} checks, ${failed.length} failed`, failed, missing('headings'), missing('lines'));
process.exitCode = failed.length ? 1 : 0;
