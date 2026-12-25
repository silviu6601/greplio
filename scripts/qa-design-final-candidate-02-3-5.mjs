#!/usr/bin/env node
// Browser checks for the six FINAL-CANDIDATE-02.3.4 reports. BASE is the protected review link (the URL ending in /).
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const DIR = 'storage/app/private/review/design-final-candidate-02-3-5';
const BASE = process.env.BASE || 'file://' + path.resolve(DIR) + '/';
const ORDER = ['identity', 'categories', 'keywords', 'services', 'description', 'reviews', 'phone', 'address', 'service_areas', 'hours', 'website', 'photos', 'posts', 'products', 'booking', 'attributes', 'social', 'category_features', 'integrity'];
const REPORTS = { handyman: 'index.html', plumber: 'plumber.html', dental: 'dental.html', restaurant: 'restaurant.html', retail: 'retail.html', hotel: 'hotel.html' };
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
        const priorities = (await page.$$('.priority-list li')).length;
        t('priorities match action plan', priorities >= 2 && priorities <= 3 && (await page.$$('#growth-actions > article')).length === priorities, priorities);
        const identity = await page.evaluate(() => [document.querySelector('.business-identity-text strong').innerText, document.querySelector('#growth-title').innerText]);
        t('headline does not repeat the business name', !identity[1].includes(identity[0].split(' - ')[0]), identity[1]);
        t('prepared work is shown', (await page.$$('#prepared-work .draft-text, #prepared-work ol li')).length >= 3);
        const body = await page.evaluate(() => document.body.innerText);
        if (type === 'plumber') t('no outreach while status unconfirmed', !/Review-request message|send it the same neutral way|Google post draft/i.test(body) && /On hold/.test(body), 'outreach shown');
        if (width < 640) {
            const below = await page.evaluate(() => document.querySelector('.ps-ring').getBoundingClientRect().bottom <= document.querySelector('.ps-overall h2').getBoundingClientRect().top + 1);
            t('score explanation sits under the ring', below);
        }
        const wording = body.match(/prototype|illustrative and|\btrading\b|enquir|depth 20|\b1 reviews\b|no authorized link/i);
        t('no draft or internal wording', !wording, wording?.[0]);
        t('search demand shown with its basis', (await page.$$('#search-demand tbody tr')).length >= 1 && /Searches are not customers/.test(body));
        t('detailed technical report linked', (await page.$$(`a[href$="details-${type}.html"]`)).length >= 1);
        goals[type] = await page.$eval('#growth-summary .strategy strong', (x) => x.innerText);
        if (width === 1440) words[type] = body.split(/\s+/).length;
        const snapshot = await page.$$eval('#opportunity-snapshot li', (l) => l.map((x) => x.innerText));
        t('main opportunity in the opening', type === 'plumber' ? snapshot.length === 0 : snapshot.length >= 1, snapshot);
        const opening = await page.$eval('#growth-summary', (x) => x.innerHTML);
        t('nine-part order', opening.indexOf('priority-panel') < opening.indexOf('id="profile-score"') && opening.indexOf('id="profile-score"') < opening.indexOf('ps-table-card') && !opening.includes('visibility-card'));
        const cell = (key, i) => rows.find((r) => r.key === key).text[i];
        t('no reply advice where every review is answered', type !== 'dental' || !/reply to (lower|unanswered)/i.test(cell('reviews', 4)), cell('reviews', 4));
        t('opening claims only measured searches', snapshot.every((x) => !/not yet checked/i.test(x)), snapshot);
        if (type === 'handyman') t('main listing is asked first', /which Google listing is your main one/i.test(await page.$eval('.priority-list li', (x) => x.innerText)));
        t('returned posts are not called recent', !/recent posts were/i.test(body));
        if (type === 'dental') t('old posts are said to be old', /none of them is recent/.test(cell('posts', 2)), cell('posts', 2));
        if (type === 'restaurant') t('short review sample is stated', /too short a period/.test(cell('reviews', 2)), cell('reviews', 2));
        if (type === 'hotel') {
            t('1 of 400 shown as 0.25%', /1 of 400\s*0\.25%/.test(body), body.match(/1 of 400[\s\S]{0,12}/)?.[0]);
            t('description mismatch under description', /spa/.test(cell('description', 2)) && !/spa/.test(cell('identity', 2)), cell('identity', 2));
        }
        t('faulty call link shown in contact section', (await page.$$('#be-contacted #call-link')).length === (['hotel', 'retail'].includes(type) ? 1 : 0));
        const direct = await page.$$eval('.comparison-table tbody tr', (r) => r.map((x) => x.innerText.split('\n')[0]));
        t('no bar counted as a hotel competitor', type !== 'hotel' || !direct.some((n) => /rooftop|lounge|\bbar\b/i.test(n.replace(/godfrey.*/i, ''))), direct);
        for (const summary of await page.$$('details.other-results > summary, details.factor-block > summary, details.calculator-details > summary, #measurement-details > summary, #management-details > summary, details.more-benefits > summary, #score-method > summary')) {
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
        if (gated.length) {
            const all = () => page.$$eval('.confirm-draft', (b) => b.map((x) => [x.checked, x.closest('article').querySelector('.copy-draft').disabled]));
            t('gated drafts start locked', (await all()).every(([c, d]) => !c && d));
            for (const box of await page.$$('#service-options input')) await box.check();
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
        t('grid expanded with 100 points', await page.$eval('#coordinate-details', (d) => d.open) && (await page.$$('#map-points > g')).length === 100);
        for (const button of buttons) {
            await button.click();
            const sum = await page.$$eval('[id^="stat-"]', (s) => s.reduce((n, x) => n + Number(x.textContent), 0));
            t(`grid keyword ${await button.getAttribute('data-keyword')}`, sum === 100 && (await button.getAttribute('aria-pressed')) === 'true', sum);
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
                for (const [name, accepted] of [['Estate sale management', true], ['Point of sale installation', true], ['New patient special', false], ['Lunch special', false], ['Best plumber in Chicago', false]]) {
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
            if (type === 'hotel') t('direct booking is covered', /Make booking direct/.test(await page.innerText('.priority-list')) && /Direct booking wording/.test(await page.innerText('#prepared-work')));
            if (type === 'retail') t('product discovery is covered', /Show shoppers what you stock/.test(await page.innerText('.priority-list')));
            if (type === 'restaurant') t('enquiry wording is provided', /Catering inquiry wording/.test(await page.innerText('#prepared-work')));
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
        const share = await page.$eval('body', () => [...document.querySelectorAll('a[href^="mailto:"]')].map((a) => decodeURIComponent(a.getAttribute('href').split('body=')[1] ?? '')));
        for (const link of share) t('share link answers', (await page.request.get(link.slice(link.indexOf('https://')))).status() === 200, link.replace(/review-access\/.*?\/\d+\/[a-f0-9]+/, 'review-access/…'));
        await page.fill('#job-revenue', '1000000000000');
        await page.fill('#direct-cost', '1');
        t('calculator never shows zero or less', (await page.textContent('#break-even-jobs')) === '1', await page.textContent('#break-even-jobs'));
        await page.click('a[href="#score-method"]');
        t('score explanation link opens it', await page.$eval('#score-method', (d) => d.open));
        await page.fill('#job-revenue', '100');
        await page.fill('#direct-cost', '60');
        t('calculator', (await page.textContent('#break-even-jobs')) === '3');
        t('CTA', (await page.getAttribute('.conversion .btn-on-dark', 'href')) === 'https://dev.greplio.com/register');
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
check('all', 0, 'strategies differ by business', new Set(Object.values(goals)).size >= 4, JSON.stringify(goals));
// Every delivery link on every page must answer.
const links = new Set();
for (const file of fs.readdirSync(DIR).filter((f) => f.endsWith('.html'))) {
    for (const m of fs.readFileSync(`${DIR}/${file}`, 'utf8').matchAll(/href="(https:\/\/dev\.greplio\.com[^"#]*)/g)) links.add(m[1].replace(/&amp;/g, '&'));
}
const request = await (await browser.newContext()).request;
for (const url of links) {
    const status = await request.get(url, { maxRedirects: 3 }).then((r) => r.status()).catch(() => 0);
    check('links', 0, url.replace(/review-access\/.*?\/\d+\/[a-f0-9]+/, 'review-access/…'), status === 200, status);
}
// Public evidence pages: no provider, model or instruction wording, and no horizontal overflow on a phone.
for (const file of fs.readdirSync(DIR).filter((f) => f.endsWith('.html') && !Object.values(REPORTS).includes(f) && !['pipeline.html', 'service-validation.html'].includes(f))) {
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
console.log(JSON.stringify({ goals, words }));
console.log(`${results.length} checks, ${failed.length} failed`);
for (const f of failed.slice(0, 25)) console.log(f.report, f.width, f.name, f.detail);
