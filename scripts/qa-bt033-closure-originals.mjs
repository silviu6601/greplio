// Administrator downloads the original provider answers on DEV; only sizes and top-level keys are printed.
import { chromium } from 'playwright';
import fs from 'node:fs';

const base = fs.readFileSync('.env.playwright', 'utf8').match(/^DEV_BASE_URL=(.*)$/m)[1].trim().replace(/["']/g, '').replace(/\/$/, '');
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, acceptDownloads: true, storageState: '/tmp/claude-0/s/866026666127/scratchpad/admin-state.json' });
const page = await context.newPage();
await page.goto(`${base}/admin/business-managers`, { waitUntil: 'networkidle' });
const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Original responses' }).first().click()]);
const text = fs.readFileSync(await download.path(), 'utf8');
const data = JSON.parse(text);
console.log(download.suggestedFilename(), text.length, 'bytes', Object.entries(data).map(([k, v]) => `${k}:${v ? Object.keys(v).length + ' keys' : 'none kept'}`));
await browser.close();
