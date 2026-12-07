import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'storage', 'app', 'greplio', 'exports', process.env.FREE_AUDIT_OUT || 'free-audit-consent');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com').replace(/\/$/, '');

async function main() {
  fs.mkdirSync(OUT, { recursive: true });
  const report = { base: BASE, issues: [], consoleErrors: [], pageErrors: [], reachedGoogle: false, finalUrl: null };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.tracing.start({ screenshots: false, snapshots: false });
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') report.consoleErrors.push(m.text().slice(0, 300)); });
  page.on('pageerror', (e) => report.pageErrors.push(String(e.message || e).slice(0, 300)));
  page.on('response', (r) => {
    if (r.url().includes('/free-audit/google/connect') && r.status() >= 400) {
      report.issues.push(`connect response HTTP ${r.status()}`);
    }
  });

  await page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'networkidle', timeout: 60000 });
  await page.getByRole('button', { name: /Connect Google Business Profile/i }).click();

  try {
    await page.waitForURL(/accounts\.google\.com/, { timeout: 45000 });
    report.reachedGoogle = true;
    const finalUrl = new URL(page.url());
    report.finalUrl = `${finalUrl.origin}${finalUrl.pathname}`;
  } catch {
    const finalUrl = new URL(page.url());
    report.finalUrl = `${finalUrl.origin}${finalUrl.pathname}`;
    const body = await page.textContent('body').catch(() => '');
    if (body.includes('Too Many Requests') || body.includes('429')) report.issues.push('reached a 429 page');
    else if (body.includes('You are trying to connect too often') || body.includes('connect Google again')) report.issues.push('reached a friendly rate-limit message');
    else report.issues.push('did not reach Google consent');
  }

  await page.screenshot({ path: path.join(OUT, 'consent-journey.png'), fullPage: false });
  await context.tracing.stop({ path: path.join(OUT, 'consent-journey-trace.zip') });
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
  process.exit(report.issues.length ? 1 : 0);
}

main().catch((e) => { console.error(e); process.exit(1); });
