// Signed-in DEV check for BUSINESS-TWIN-03.2. ADMIN_ENV names a file with ADMIN_QA_EMAIL/PASSWORD. MODE=refresh presses "Refresh now" once.
import { chromium } from 'playwright';
import fs from 'node:fs';

const read = (file) => Object.fromEntries(fs.readFileSync(file, 'utf8').split('\n')
    .filter((line) => /^[A-Z_0-9]+=/.test(line)).map((line) => [line.slice(0, line.indexOf('=')), line.slice(line.indexOf('=') + 1).replace(/^["']|["']$/g, '')]));
const env = { ...read('.env.playwright'), ...(process.env.ADMIN_ENV ? read(process.env.ADMIN_ENV) : {}) };
const out = process.env.OUT ?? 'docs/ai-gbp-manager/evidence/business-twin-03-2';
fs.mkdirSync(out, { recursive: true });
const root = env.DEV_BASE_URL.replace(/\/$/, '');
const base = `${root}/dashboard/${env.DEV_TENANT_UUID}/locations/${process.env.LOCATION ?? '106'}`;
const problems = [];
const results = {};
const browser = await chromium.launch();

const signIn = async (email, password) => {
    const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 }, timezoneId: 'Europe/Bucharest' })).newPage();
    page.on('console', (m) => m.type() === 'error' && problems.push(`console: ${m.text()}`));
    page.on('pageerror', (e) => problems.push(`page: ${e.message}`));
    page.on('response', (r) => r.status() >= 400 && problems.push(`${r.status()} ${new URL(r.url()).pathname}`));
    await page.goto(`${root}/login`);
    await page.fill('input[type=email]', email);
    await page.fill('input[type=password]', password);
    await Promise.all([page.waitForURL((u) => !u.pathname.endsWith('/login')), page.click('button[type=submit]')]);
    return page;
};
const capture = async (page, name, url, widths = [1440, 390]) => {
    for (const width of widths) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(url, { waitUntil: 'networkidle' });
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        if (overflow > 1) problems.push(`sideways scroll ${overflow}px on ${name} at ${width}`);
        await page.screenshot({ path: `${out}/${name}-${width}.png`, fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    results[name] = (await page.locator('main').innerText()).replace(/\n{2,}/g, '\n');
};

const customer = await signIn(env.DEV_EMAIL, env.DEV_PASSWORD);
if (process.env.MODE === 'refresh') {
    await customer.goto(`${base}/business-twin`, { waitUntil: 'networkidle' });
    await customer.getByRole('button', { name: 'Refresh now' }).click();
    await customer.getByText('Refresh started').first().waitFor();
    await customer.waitForTimeout(180000);
}
await capture(customer, 'home', `${base}/overview`);
await capture(customer, 'opportunities', `${base}/opportunities`);
await capture(customer, 'services', `${base}/services`);
await capture(customer, 'twin-overview', `${base}/business-twin`);
await capture(customer, 'twin-data', `${base}/business-twin?tab=json`, [1440, 768, 390, 320]);
await capture(customer, 'twin-history', `${base}/business-twin?tab=history`);
await capture(customer, 'twin-ai', `${base}/business-twin?tab=ai`);
await capture(customer, 'reviews', `${base}/reviews`);
results.customer_sees_originals = results['twin-data'].includes('Original public listing response');
const foreign = await customer.goto(`${root}/dashboard/${env.DEV_TENANT_UUID}/locations/75/business-twin`);
results.other_workspace_status = foreign.status();
const adminDenied = await customer.goto(`${root}/admin/ai-tasks`);
results.customer_admin_status = adminDenied.status();
// The two refusals above are expected.
for (let i = problems.length - 1; i >= 0; i--) if (/\/locations\/75\/|\/admin\/ai-tasks|status of 40[34]/.test(problems[i])) problems.splice(i, 1);

if (env.ADMIN_QA_EMAIL) {
    const admin = await signIn(env.ADMIN_QA_EMAIL, env.ADMIN_QA_PASSWORD);
    await capture(admin, 'admin-tasks', `${root}/admin/ai-tasks`);
    await capture(admin, 'admin-task-assessment', `${root}/admin/ai-tasks/business_manager/business_assessment`);
    await capture(admin, 'admin-history', `${root}/admin/ai-history`, [1440]);
}
results.problems = problems;
fs.writeFileSync(`${out}/results.json`, JSON.stringify(results, null, 2));
console.log(JSON.stringify({ problems, originals: results.customer_sees_originals, foreign: results.other_workspace_status, admin: results.customer_admin_status }));
await browser.close();
