// Signed-in DEV check of the AI Brain control centre. PHASE=inspect|change|rollback|final
import { chromium } from 'playwright';
import fs from 'node:fs';

const env = Object.fromEntries([process.env.ADMIN_ENV, '.env.playwright'].flatMap((file) => fs.readFileSync(file, 'utf8').split('\n'))
    .filter((line) => /^[A-Z_0-9]+=/.test(line)).map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const out = process.env.OUT ?? 'docs/ai-gbp-manager/evidence/business-twin-03-1-ai-brain';
fs.mkdirSync(out, { recursive: true });
const base = env.DEV_BASE_URL.replace(/\/$/, '');
const phase = process.env.PHASE ?? 'inspect';
const problems = [];
const results = {};

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
page.on('pageerror', (e) => problems.push(`page: ${e.message}`));
page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));

await page.goto(`${base}/login`);
await page.fill('input[type=email]', env.ADMIN_QA_EMAIL);
await page.fill('input[type=password]', env.ADMIN_QA_PASSWORD);
await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);

const open = async (path) => {
    await page.goto(`${base}/admin/${path}`, { waitUntil: 'networkidle' });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (overflow > 1) problems.push(`sideways scroll ${overflow}px on ${path} at ${page.viewportSize().width}`);
    return (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n');
};
const shot = (name) => page.screenshot({ path: `${out}/${name}.png`, fullPage: true });
const task = 'ai-tasks/business_manager/business_assessment';
const dialog = () => page.locator('.fi-modal-window:visible');
const done = async (title, timeout = 60000) => {
    const note = page.locator('.fi-no-notification').filter({ hasText: new RegExp(`${title}|Not done`) }).first();
    await note.waitFor({ timeout });
    results[`notice: ${title}`] = (await note.innerText()).replace(/\n+/g, ' ');
    await page.waitForLoadState('networkidle');
};

if (phase === 'inspect') {
    for (const width of [1440, 768, 390, 320]) {
        await page.setViewportSize({ width, height: width > 700 ? 900 : 740 });
        for (const [name, path] of Object.entries({ brain: 'ai-brain', tasks: 'ai-tasks', providers: 'ai-providers', task, history: 'ai-history', module: 'ai-brain/business_manager' })) {
            const text = await open(path);
            if (width === 1440) results[name] = text;
            if ([1440, 390].includes(width)) await shot(`${name}-${width}`);
        }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await open('ai-providers');
    for (let i = 0; i < 2; i++) {
        await page.getByRole('button', { name: 'Test connection (free)' }).nth(i).click();
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(4000);
    }
    results.providersTested = await page.locator('main').innerText();
    await shot('providers-tested-1440');
}

if (phase === 'change') {
    await open(task);
    await page.getByRole('button', { name: 'Change model or wording' }).click();
    await dialog().waitFor();
    await dialog().locator('select').first().selectOption('deepseek/deepseek-v4-pro');
    const wording = dialog().locator('textarea').first();
    await wording.fill(`${await wording.inputValue()}\nKeep each opportunity title under ten words.`);
    await shot('change-modal-1440');
    await dialog().getByRole('button', { name: 'Save draft' }).click();
    await done('Draft saved');
    results.draft = await open(task);
    await shot('draft-1440');
    await page.getByRole('button', { name: 'Test', exact: true }).first().click();
    await dialog().getByRole('button', { name: 'Run test' }).click();
    await done('Test finished', 300000);
    await open(task);
    await page.locator('summary', { hasText: 'Compare results' }).first().click();
    results.tested = await page.locator('main').innerText();
    await shot('tested-1440');
    const approve = page.getByRole('button', { name: 'Approve' });
    if (await approve.count()) {
        await approve.first().click();
        await done('Version approved');
        await open(task);
        await page.getByRole('button', { name: 'Activate', exact: true }).first().click();
        await dialog().getByRole('button', { name: 'Confirm' }).click();
        await done('Version activated');
        results.activated = await open(task);
        results.tasksAfter = await open('ai-tasks');
        await shot('activated-tasks-1440');
    }
}

if (phase === 'rollback') {
    results.beforeRollback = await open(task);
    await page.locator('summary', { hasText: 'Configuration used' }).first().click();
    results.execution = await page.locator('main').innerText();
    await shot('execution-new-model-1440');
    await open(task);
    await page.getByRole('button', { name: 'Roll back' }).first().click();
    await dialog().getByRole('button', { name: 'Confirm' }).click();
    await done('Previous version restored');
    results.afterRollback = await open(task);
    await shot('rolled-back-1440');
}

if (phase === 'final') {
    results.task = await open(task);
    await page.locator('summary', { hasText: 'Configuration used' }).first().click();
    results.execution = await page.locator('main').innerText();
    await shot('execution-restored-1440');
    results.history = await open('ai-history');
    await shot('history-final-1440');
    results.historyFull = await page.locator('main').innerText();
    await page.setViewportSize({ width: 390, height: 740 });
    await open(task);
    await shot('task-final-390');
}

if (phase === 'preview') {
    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: width > 700 ? 900 : 740 });
        await open(task);
        // Versions are listed newest first: the first one is the rolled-back candidate.
        await page.getByRole('button', { name: 'Preview' }).first().click();
        await page.getByText('Exact request of v3').waitFor();
        const text = await page.locator('main').innerText();
        results[`preview-${width}`] = { candidateWording: text.includes('under ten words'), stillRuns: text.includes('deepseek-flash') };
        await shot(`preview-candidate-${width}`);
    }
}

await browser.close();
fs.writeFileSync(`${out}/results-${phase}.json`, JSON.stringify({ problems, results }, null, 2));
console.log(JSON.stringify({ problems: [...new Set(problems)], notices: Object.fromEntries(Object.entries(results).filter(([k]) => k.startsWith('notice'))) }, null, 2));
