#!/usr/bin/env node
// Browser checks of application-generated growth reports. URLS is a private JSON file of {report id: protected link};
// OUT is a private folder for screenshots and results. Usage: URLS=... OUT=... node scripts/qa-growth-report.mjs
import fs from 'node:fs';
import { chromium } from 'playwright';

const DIR = process.env.OUT;
const REPORTS = JSON.parse(fs.readFileSync(process.env.URLS, 'utf8'));
const ORDER = ['identity', 'categories', 'keywords', 'services', 'description', 'reviews', 'phone', 'address', 'service_areas', 'hours', 'website', 'photos', 'posts', 'products', 'booking', 'attributes', 'social', 'category_features', 'integrity'];
const results = [];
const goals = {}, words = {};
const check = (report, width, name, ok, detail = '') => results.push({ report, width, name, ok: !!ok, detail: ok ? '' : String(detail).slice(0, 200) });
fs.mkdirSync(`${DIR}/screenshots`, { recursive: true });

const browser = await chromium.launch(process.env.CHROMIUM ? { executablePath: process.env.CHROMIUM } : {});
for (const [type, file] of Object.entries(REPORTS)) {
    for (const width of [1440, 768, 390, 320]) {
        const context = await browser.newContext({ viewport: { width, height: 900 }, permissions: ['clipboard-read', 'clipboard-write'] });
        const page = await context.newPage();
        const errors = [];
        page.on('console', (m) => m.type() === 'error' && !/status of 503/.test(m.text()) && errors.push(m.text()));
        page.on('pageerror', (e) => errors.push(e.message));
        await page.goto(file, { waitUntil: 'load' });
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
        const status = await page.evaluate(() => !!document.querySelector('#be-contacted') && !document.querySelector('#opportunity-snapshot'));
        const sequence = await page.evaluate(() => ['#growth-title', '#opportunity-snapshot', '#growth-priorities', '#profile-score', '#ps-table-title'].map((s) => document.querySelector(s)).filter(Boolean)
            .map((x) => x.getBoundingClientRect().top + scrollY));
        t('opening order: headline, growth, priorities, score, assessment', sequence.every((v, i) => i === 0 || v > sequence[i - 1]), sequence);
        t('opportunity section titled', status || /Where you could attract more customers/.test(await page.innerText('#opportunity-snapshot')));
        const early = await page.evaluate(() => { const g = document.querySelector('#how-greplio-helps'); return g && { n: g.querySelectorAll('li').length, button: !!g.querySelector('.btn-register'), before: !!(g.compareDocumentPosition(document.querySelector('.ps-table-card')) & 4) }; });
        t('three growth benefits and an early button before the assessment', status ? !early : early && early.n === 3 && early.button && early.before, JSON.stringify(early));
        const benefits = await page.$$eval('article.benefit', (a) => a.map((x) => [x.checkVisibility(), /Greplio:/.test(x.innerText), /You:/.test(x.innerText), /Availability:/.test(x.innerText)]));
        t('seven benefits open with pain, work, owner part and availability', benefits.length === 7 && benefits.every((b) => b.every(Boolean)), JSON.stringify(benefits));
        const cta = await page.evaluate(() => { const b = document.querySelector('.closing .btn-register'), c = b.closest('.closing'), a = document.querySelector('.share-link a'), r = b.getBoundingClientRect();
            return { w: r.width, c: c.clientWidth - parseFloat(getComputedStyle(c).paddingLeft) * 2, h: r.height, under: a.getBoundingClientRect().top >= r.bottom, size: parseFloat(getComputedStyle(a).fontSize), share: decodeURIComponent(a.getAttribute('href')) }; });
        t('primary button fills the card', cta.w >= cta.c - 2 && cta.h >= 56, JSON.stringify(cta));
        t('share is a small link underneath', cta.under && cta.size <= 14, JSON.stringify(cta));
        await page.focus('.closing .btn-register');
        await page.keyboard.press('Shift+Tab'); await page.keyboard.press('Tab');
        t('primary button reachable by keyboard with a visible focus', await page.$eval('.closing .btn-register', (b) => document.activeElement === b && getComputedStyle(b).outlineStyle !== 'none'));
        const kickers = await page.$$eval('.kicker', (k) => k.map((x) => parseInt(x.textContent, 10)).filter(Boolean));
        t('sections numbered in sequence', kickers.length === 8 && kickers.every((n, i) => n === i + 1), kickers);
        const found = Object.fromEntries(rows.map((r) => [r.key, r.text[2]]));
        t('no contradictory post finding', !(/newest visible post|recent post|posts offer/.test(found.posts) && /No posts were returned/.test(found.posts)), found.posts);
        t('no score without a finding', !rows.some((r) => /\d%/.test(r.text[1].split('\n')[0]) && r.text[2].startsWith('Nothing could be verified')));
        const priorities = (await page.$$('.priority-list li')).length;
        t('priorities match action plan', priorities >= 1 && priorities <= 3 && (await page.$$('#growth-actions > article')).length === priorities, priorities);
        const identity = await page.evaluate(() => [document.querySelector('.business-identity-text strong').innerText, document.querySelector('#growth-title').innerText]);
        t('headline does not repeat the business name', !identity[1].includes(identity[0].split(' - ')[0]), identity[1]);
        t('prepared work is shown', (await page.$$('#prepared-work .draft-text, #prepared-work ol li')).length >= 3);
        const body = await page.evaluate(() => document.body.innerText);
        const wording = body.match(/prototype|illustrative and|(still|currently) trading|enquir|depth 20|\b1 reviews\b|no authorized link/i);
        t('no draft or internal wording', !wording, wording?.[0]);
        t('search demand shown with its basis', (await page.$$('#search-demand tbody tr')).length >= 1 && /Searches are not customers/.test(body));
        t('detailed technical report linked', (await page.$$('a[href*="detailed=1"]')).length >= 1);
        goals[type] = await page.$eval('#growth-summary .strategy strong', (x) => x.innerText);
        if (width === 1440) words[type] = body.split(/\s+/).length;
        const snapshot = await page.$$eval('#opportunity-snapshot li', (l) => l.map((x) => x.innerText));
        t('opportunities show demand, market and visibility', status || (snapshot.length >= 1 && snapshot.every((x) => /estimated monthly searches in/.test(x) && /(Top three at|Not yet measured|Measurement unavailable)/.test(x) && /Next step:/.test(x))), snapshot);
        t('unmeasured searches are not called missing', snapshot.every((x) => !/Not yet measured|Measurement unavailable/.test(x) || !/At none of the places|Untapped/i.test(x)), snapshot);
        for (const summary of await page.$$('details.other-results > summary, details.factor-block > summary, details.calculator-details > summary, #measurement-details > summary, #management-details > summary, #score-method > summary')) {
            await summary.click();
            t(`opens "${(await summary.innerText()).slice(0, 40)}"`, await summary.evaluate((x) => x.parentElement.open));
        }
        t('no overflow with details open', (await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)) <= 0);
        // Copy buttons put exactly the shown draft on the clipboard; unconfirmed services must be ticked first.
        for (const button of await page.$$('#prepared-work .copy-draft')) {
            const title = await button.evaluate((b) => b.closest('article').querySelector('h3').textContent);
            if (await button.isDisabled()) {
                const box = await button.evaluate((b) => !!b.closest('article').querySelector('.confirm-draft'));
                if (!box) continue;
                await (await button.evaluateHandle((b) => b.closest('article').querySelector('.confirm-draft'))).asElement().check();
                t(`${title}: copy enabled after confirmation`, !(await button.isDisabled()));
            }
            await button.click();
            const [copied, shown] = [await page.evaluate(() => navigator.clipboard.readText()), await button.evaluate((b) => b.closest('article').querySelector('.draft-text').textContent.trim())];
            t(`${title}: copies the draft`, copied === shown, copied);
            await button.evaluate((b) => { const box = b.closest('article').querySelector('.confirm-draft'); if (box?.checked) box.click(); });
        }
        // No draft that names a suggested service can be copied until that service is confirmed.
        const open = await page.evaluate(() => {
            const names = [...document.querySelectorAll('#service-options input')].map((i) => i.value.toLowerCase());
            return [...document.querySelectorAll('#prepared-work .prepared-card')].filter((c) => /^(Google post|Description) draft$/.test(c.querySelector('h3').textContent))
                .filter((c) => names.some((n) => c.querySelector('.draft-text').textContent.toLowerCase().includes(n)) && !c.querySelector('.confirm-draft')).map((c) => c.querySelector('h3').textContent);
        });
        t('drafts naming suggested services need confirmation', open.length === 0, open);
        const gated = await page.$$('.confirm-draft');
        // Without a questionnaire each draft is unlocked by its own confirmation box.
        if (gated.length && !(await page.$('#service-options input'))) {
            const locked = () => page.$$eval('.confirm-draft', (b) => b.map((x) => x.closest('article').querySelector('.copy-draft').disabled));
            t('gated drafts start locked', (await locked()).every(Boolean));
            for (const box of gated) await box.check();
            t('confirming unlocks the drafts', (await locked()).every((d) => !d), await locked());
            for (const box of gated) await box.uncheck();
            t('unticking locks them again', (await locked()).every(Boolean));
        } else if (gated.length) {
            const all = () => page.$$eval('.confirm-draft', (b) => b.map((x) => [x.checked, x.closest('article').querySelector('.copy-draft').disabled]));
            t('gated drafts start locked', (await all()).every(([c, d]) => !c && d));
            for (const box of await page.$$('#service-options input')) await box.check();
            // A draft that also makes a claim is only ever unlocked by its own box.
            for (const box of await page.$$('.confirm-draft[data-claims]')) await box.check();
            t('questionnaire unlocks the drafts', (await all()).every(([c, d]) => c && !d), await all());
            await page.check('.confirm-draft');
            const unrelated = await page.$$eval('#service-options input', (i) => { const named = [...document.querySelectorAll('.confirm-draft')].flatMap((b) => JSON.parse(b.dataset.services)); return i.map((x) => x.value).filter((v) => !named.includes(v)); });
            for (const box of await page.$$('#service-options input')) await box.uncheck();
            if (unrelated.length) {
                await page.check('.confirm-draft');
                await page.check(`#service-options input[value="${unrelated[0]}"]`);
                t('an unrelated selection keeps a confirmation', await page.$eval('.confirm-draft', (b) => b.checked));
                await page.uncheck(`#service-options input[value="${unrelated[0]}"]`);
                await page.uncheck('.confirm-draft');
            }
            for (const box of await page.$$('.confirm-draft[data-claims]')) await box.uncheck();
            for (const box of await page.$$('#service-options input')) { await box.check(); await box.uncheck(); }
            t('unticking locks them again', (await all()).every(([c, d]) => !c && d));
        }
        const offered = await page.$$eval('#prepared-work .prepared-card', (c) => c.filter((x) => x.querySelector('h3').textContent === 'Description draft').map((x) => x.querySelector('.draft-text').textContent));
        t('no appended unconfirmed service list', !offered.some((d) => /Services include/.test(d)), offered);
        const described = await page.$$eval('#prepared-work .prepared-card', (cards) => cards.filter((c) => c.querySelector('h3')?.textContent === 'Description draft').map((c) => c.querySelector('.draft-text').textContent));
        t('description draft within Google rules', described.every((d) => d.length <= 750 && !/https?:|www\.|\.com\b|\$\d|claims|is described|suggests|please confirm/i.test(d)), described.join(' '));
        t('planned price wording kept', /\$99/.test(body) && /not available for purchase yet/.test(body));
        const dead = await page.$$eval('a[href^="#"]', (a) => a.map((x) => x.getAttribute('href')).filter((h) => h.length > 1 && !document.querySelector(h)));
        t('in-page links resolve', dead.length === 0, dead);
        const visible = await page.evaluate(() => document.body.innerText);
        const leak = visible.match(/dataforseo|deepseek|openai|chatgpt|anthropic|prompt id|estimated cost|execution id|website\.p\d|reviews\.r\d|listing\.\w+_?/i);
        t('no internal wording', !leak, leak?.[0]);
        // Interactions
        const buttons = await page.$$('[data-keyword]');
        t('grid expanded with every sampled point', await page.$eval('#coordinate-details', (d) => d.open) && [9, 25, 49, 81, 100].includes((await page.$$('#map-points > g')).length));
        for (const button of buttons) {
            await button.click();
            const sum = await page.$$eval('[id^="stat-"]', (s) => s.reduce((n, x) => n + Number(x.textContent), 0));
            t(`grid keyword ${await button.getAttribute('data-keyword')}`, sum === (await page.$$('#map-points > g')).length && (await button.getAttribute('aria-pressed')) === 'true', sum);
        }
        const services = new Set(['Test service', 'Office cleaning', 'Gutter cleaning', 'x'.repeat(80)]);
        await page.route('**/service-check', (route) => route.fulfill({ json: { type: services.has(route.request().postDataJSON().entry) ? 'service' : 'promotion' } }));
        const settled = () => page.waitForFunction(() => !/^Checking/.test(document.querySelector('.other-service-help')?.textContent ?? ''));
        if (await page.$('#service-questionnaire')) {
            const first = await page.$('#service-options input');
            if (first) await first.check();
            await page.check('#other-service-toggle');
            await page.fill('#other-service-name', 'Test service');
            await settled();
            const state = await page.evaluate(() => [document.getElementById('prepared-services-preview')?.innerText, document.getElementById('prepared-description')?.innerText]);
            t('selections reach both drafts', state[0]?.includes('Test service') && state[1]?.includes('Test service'), JSON.stringify(state));
        }
        if (await page.$('#service-questionnaire')) {
            for (const box of await page.$$('#service-options input')) await box.check();
            const text = await page.textContent('#service-preview-summary');
            const [, confirmed, offered] = text.match(/(\d+) of (\d+)/) ?? [];
            t('confirmed count never exceeds suggestions', confirmed !== undefined && Number(confirmed) === Number(offered), text);
        }
        if (await page.$('#other-service-name')) {
            for (const box of await page.$$('#service-options input')) await box.uncheck();
            await page.check('#other-service-toggle');
            await page.fill('#other-service-name', '');
            const needs = await page.$('[data-needs-services]');
            if (needs) t('selected-services copy disabled without a service', await needs.isDisabled());
            for (const [name, accepted] of [['Office cleaning', true], ['Cash discount', false]]) {
                await page.fill('#other-service-name', name);
                t(`"${name}" waits for the check`, /^Checking/.test(await page.textContent('.other-service-help')) && !(await page.textContent('#prepared-description')).includes(name));
                await settled();
                t(`service name "${name}" ${accepted ? 'kept' : 'rejected'}`, (await page.textContent('#prepared-description')).includes(name) === accepted);
            }
            await page.route('**/service-check', (route) => route.fulfill({ status: 503, body: '' }));
            await page.fill('#other-service-name', 'Roof repair');
            await settled();
            t('an entry that cannot be checked is not added', !(await page.textContent('#prepared-description')).includes('Roof repair') && /could not check/.test(await page.textContent('.other-service-help')));
            await page.unroute('**/service-check');
            if (width === 1440) {
                for (const [name, accepted] of [['Free parking', true], ['Complimentary breakfast', true], ['Estate sale management', true], ['New patient special', false], ['Lunch special', false], ['Best plumber in Chicago', false]]) {
                    await page.fill('#other-service-name', name);
                    await settled();
                    t(`live check "${name}" ${accepted ? 'accepted' : 'rejected'}`, (await page.textContent('#prepared-description')).includes(name) === accepted, await page.textContent('.other-service-help'));
                }
            }
            await page.route('**/service-check', (route) => route.fulfill({ json: {} }));
            await page.fill('#other-service-name', 'Chimney sweeping');
            await settled();
            t('an answer without a type is not added or retried', /could not check/.test(await page.textContent('.other-service-help')) && !(await page.textContent('#prepared-description')).includes('Chimney sweeping'));
            await page.unroute('**/service-check');
            await page.route('**/service-check', (route) => route.fulfill({ json: { type: 'service' } }));
            const picks = await page.$$('.product-pick');
            if (picks.length) {
                const button = await page.$('#product-picks .copy-draft');
                t('product line starts locked', await button.isDisabled());
                await picks[0].check();
                t('product line uses only ticked items', !(await button.isDisabled()) && (await page.textContent('#product-picks .draft-text')).startsWith('In our store you can find '));
                await picks[0].uncheck();
                t('product line locks again', await button.isDisabled());
            }
            await page.fill('#other-service-name', 'Gutter cleaning');
            await settled();
            if (needs) {
                await needs.click();
                t('selected-services draft copies the selection', (await page.evaluate(() => navigator.clipboard.readText())).includes('Gutter cleaning'));
            }
            await page.fill('#other-service-name', 'x'.repeat(80));
            await settled();
            t('long service name does not overflow', (await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)) <= 0);
        }
        await page.fill('#job-revenue', '1000000000000');
        await page.fill('#direct-cost', '1');
        t('calculator never shows zero or less', (await page.textContent('#break-even-jobs')) === '1', await page.textContent('#break-even-jobs'));
        await page.click('a[href="#score-method"]');
        t('score explanation link opens it', await page.$eval('#score-method', (d) => d.open));
        for (const [revenue, cost] of [['', '10'], ['0', '0'], ['-5', '1'], ['50', '80'], ['50', '50'], ['100', '-4']]) {
            await page.fill('#job-revenue', revenue);
            await page.fill('#direct-cost', cost);
            const answer = await page.textContent('#break-even-jobs');
            t(`calculator handles revenue "${revenue}" cost "${cost}"`, !/NaN|Infinity|^-|^0$/.test(answer.trim()), answer);
        }
        await page.fill('#job-revenue', '100');
        await page.fill('#direct-cost', '60');
        t('calculator', (await page.textContent('#break-even-jobs')) === '3');
        const headings = await page.$$eval('h1,h2,h3,h4,h5,h6', (h) => h.filter((x) => x.checkVisibility()).map((x) => [+x.tagName[1], x.textContent.trim().slice(0, 30)]));
        const skipped = headings.filter(([level], i) => i > 0 && level > headings[i - 1][0] + 1);
        t('headings never skip a level', headings[0]?.[0] === 1 && skipped.length === 0, JSON.stringify(skipped.slice(0, 3)));
        const unnamed = await page.$$eval('input:not([type=hidden]), button, select, textarea, a[href]', (c) => c.filter((x) => x.checkVisibility()
            && !(x.labels?.length || x.getAttribute('aria-label') || x.getAttribute('aria-labelledby') || x.textContent.trim() || x.title)).map((x) => x.outerHTML.slice(0, 80)));
        t('every control has a name', unnamed.length === 0, unnamed.join(' '));
        // Every suggested service can be selected, removed and selected again from the keyboard.
        const stuck = [];
        for (const box of await page.$$('#service-options input')) {
            const value = await box.getAttribute('value');
            if (await box.isChecked()) await box.uncheck();
            await box.focus();
            const seen = [];
            for (let i = 0; i < 4; i++) {
                await page.keyboard.press('Space');
                seen.push(await box.isChecked(), await page.$$eval('#service-preview-list .confirmed', (c, v) => c.some((x) => x.textContent === `${v} · confirmed`), value));
            }
            if (JSON.stringify(seen) !== JSON.stringify([true, true, false, false, true, true, false, false])) stuck.push(`${value}: ${seen}`);
        }
        t('services select, deselect and reselect', stuck.length === 0, stuck.join('; '));
        const internal = await page.$$eval('a[href]', (a) => a.map((x) => x.href).filter((h) => /(-evidence|scoring-|review|registry|ai-results|qa)[^/]*\.(html|json)/.test(h)));
        t('no internal review page linked', internal.length === 0, internal.join(' '));
        t('no console errors', errors.length === 0, errors.join(' | '));
        {
            await page.reload({ waitUntil: 'load' });
            await page.evaluate(() => scrollTo({ top: 0, behavior: 'instant' }));
            await page.screenshot({ path: `${DIR}/screenshots/${type}-${width}.png` });
            if (width === 1440 || width === 390) {
                await page.screenshot({ path: `${DIR}/screenshots/${type}-${width}-full.png`, fullPage: true });
                await page.addStyleTag({ content: '.masthead{position:static!important}' });
                await (await page.$('#prepared-work')).screenshot({ path: `${DIR}/screenshots/${type}-prepared-${width}.png` });
            }
        }
        await context.close();
    }
}
// Touch screens: each suggestion can be tapped on, off and on again.
for (const [type, url] of Object.entries(REPORTS)) {
    const context = await browser.newContext({ viewport: { width: 390, height: 900 }, hasTouch: true, isMobile: true });
    const page = await context.newPage();
    await page.goto(url);
    const stuck = [];
    for (const box of await page.$$('#service-options input')) {
        const label = await box.evaluateHandle((i) => i.closest('label') ?? document.querySelector(`label[for="${i.id}"]`));
        const seen = [];
        for (let i = 0; i < 3; i++) {
            await label.asElement().tap();
            seen.push(await box.isChecked());
        }
        if (JSON.stringify(seen) !== '[true,false,true]') stuck.push(`${await box.getAttribute('value')}: ${seen}`);
    }
    check(type, 390, 'services can be tapped on, off and on', stuck.length === 0, stuck.join('; '));
    await context.close();
}
// The offline copy, the other views and the way into registration.
for (const [type, url] of Object.entries(REPORTS)) {
    const context = await browser.newContext({ viewport: { width: 390, height: 900 } });
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    const download = await context.request.get(`${url}/download`);
    const offline = await download.text();
    check(type, 390, 'standalone downloads without the access token', download.status() === 200 && !offline.includes(url.split('/').pop()), download.status());
    fs.writeFileSync(`${DIR}/standalone/${type}.html`, offline);
    await context.setOffline(true);
    await page.goto(`file://${fs.realpathSync(`${DIR}/standalone/${type}.html`)}`);
    check(type, 390, 'standalone works offline', [9, 25, 49, 81, 100].includes((await page.$$('#map-points > g')).length) && errors.length === 0 && (await page.$$('article.benefit')).length === 7
        && (await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)) <= 0, errors.join(' | '));
    await context.setOffline(false);
    for (const [view, marker] of [['?view=evidence', 'All searches considered'], ['?detailed=1', '']]) {
        const response = await page.goto(url + view);
        const text = await page.innerText('body');
        check(type, 390, `${view} view answers`, response.status() === 200 && text.includes(marker) && !/dataforseo|deepseek|openai|anthropic/i.test(text), response.status());
    }
    await page.goto(url);
    // The registration route is rate limited; a limited attempt is waited out and repeated.
    const answered = page.waitForResponse((r) => r.request().method() === 'POST', { timeout: 30000 });
    await page.click('.btn-register');
    if ((await answered).status() === 429) {
        await page.waitForTimeout(65000);
        await page.goto(url);
        await page.click('.btn-register');
    }
    await page.waitForURL(/register/, { timeout: 30000 }).catch(() => {});
    check(type, 390, 'the button opens registration', /\/register/.test(page.url()) && (await page.$('input[type=email]')), page.url().replace(/report\/[A-Za-z0-9]+/, 'report/…'));
    await context.close();
}
await browser.close();
const failed = results.filter((r) => !r.ok);
fs.writeFileSync(`${DIR}/qa.json`, JSON.stringify({ generated_at: new Date().toISOString(), checks: results.length, failed: failed.length, results }, null, 1));
console.log(JSON.stringify({ goals, words }));
console.log(`${results.length} checks, ${failed.length} failed`);
for (const f of failed.slice(0, 25)) console.log(f.report, f.width, f.name, f.detail);
