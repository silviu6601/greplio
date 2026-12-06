import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'storage', 'app', 'greplio', 'exports', process.env.FREE_AUDIT_OUT || 'free-audit-journey');
const BASE = (process.env.PLAYWRIGHT_BASE_URL || 'https://dev.greplio.com').replace(/\/$/, '');
const VIEWPORTS = [
  ['320', 320, 720],
  ['390', 390, 844],
  ['768', 768, 1024],
  ['1440', 1440, 1000],
];
const QUERY = process.env.FREE_AUDIT_QUERY || 'La Umbrelute';

async function main() {
  fs.mkdirSync(OUT, { recursive: true });
  const report = { base: BASE, pages: [], issues: [], consoleErrors: [], pageErrors: [] };
  const browser = await chromium.launch({ headless: true });

  for (const [label, width, height] of VIEWPORTS) {
    const context = await browser.newContext({ viewport: { width, height } });
    await context.tracing.start({ screenshots: false, snapshots: false });
    const page = await context.newPage();
    page.on('console', (message) => {
      if (message.type() === 'error') report.consoleErrors.push(`${label}: ${message.text().slice(0, 300)}`);
    });
    page.on('pageerror', (error) => report.pageErrors.push(`${label}: ${String(error.message || error).slice(0, 300)}`));

    await page.goto(`${BASE}/free-business-analysis`, { waitUntil: 'networkidle', timeout: 60000 });
    await page.waitForTimeout(800);

    const body = await page.textContent('body');
    if (!body.includes('Get your free Google Business Profile audit.')) report.issues.push(`${label}: headline missing`);
    if (!body.includes('Get my free audit')) report.issues.push(`${label}: primary action missing`);
    if (!body.includes('Connect Google Business Profile')) report.issues.push(`${label}: connect action missing`);

    const inputCount = await page.locator('input#prospect-place').count();
    if (inputCount !== 1) report.issues.push(`${label}: autocomplete input count ${inputCount}`);

    const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
    if (overflow > 0) report.issues.push(`${label}: horizontal overflow ${overflow}px`);

    await page.locator('input#prospect-place').click();
    await page.locator('input#prospect-place').fill(QUERY);
    const pac = page.locator('.pac-container .pac-item').first();
    try {
      await pac.waitFor({ state: 'visible', timeout: 15000 });
      await pac.click();
    } catch {
      report.issues.push(`${label}: autocomplete suggestion did not appear`);
      await page.screenshot({ path: path.join(OUT, `free-audit-${label}.png`), fullPage: false });
      await context.close();
      continue;
    }

    await page.waitForTimeout(600);
    await page.getByRole('button', { name: /Get my free audit/i }).click();

    try {
      await page.getByRole('button', { name: /Generate my audit/i }).first().waitFor({ state: 'visible', timeout: 30000 });
      const candidateName = await page.locator('section[aria-labelledby="matches-heading"] .font-bold').first().textContent().catch(() => '');
      if (candidateName.trim() === '') report.issues.push(`${label}: candidate name missing`);
      await page.getByRole('button', { name: /Generate my audit/i }).first().click();
    } catch {
      report.issues.push(`${label}: candidate list did not appear`);
    }

    try {
      await page.getByText(/Open shareable report|Download PDF|Improvements|opportunities/i).first().waitFor({ state: 'visible', timeout: 90000 });
    } catch {
      report.issues.push(`${label}: report did not complete within timeout`);
    }

    const pdfCount = await page.getByText('Download PDF').count();
    if (pdfCount === 0) report.issues.push(`${label}: PDF download link missing`);
    else if (label === '1440') {
      const pdfPath = path.join(OUT, `free-audit-${label}.pdf`);
      const [download] = await Promise.all([
        page.waitForEvent('download', { timeout: 30000 }).catch(() => null),
        page.getByText('Download PDF').first().click(),
      ]);
      if (download) {
        await download.saveAs(pdfPath);
        const pdfHeader = fs.readFileSync(pdfPath).subarray(0, 5).toString('ascii');
        if (pdfHeader !== '%PDF-') report.issues.push(`${label}: downloaded file is not a valid PDF (${pdfHeader})`);
        else {
          const pdfBytes = fs.statSync(pdfPath).size;
          if (pdfBytes < 500) report.issues.push(`${label}: downloaded PDF is suspiciously small (${pdfBytes} bytes)`);
        }
      } else {
        report.issues.push(`${label}: PDF download did not start`);
      }
    }

    await page.screenshot({ path: path.join(OUT, `free-audit-${label}.png`), fullPage: true });
    await context.tracing.stop({ path: path.join(OUT, `free-audit-${label}-trace.zip`) });
    report.pages.push({
      viewport: label,
      screenshot: path.relative(ROOT, path.join(OUT, `free-audit-${label}.png`)),
      trace: path.relative(ROOT, path.join(OUT, `free-audit-${label}-trace.zip`)),
      overflow,
      pdfLink: pdfCount > 0,
    });

    await context.close();
  }

  await browser.close();
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2));
  console.log(JSON.stringify(report, null, 2));
  process.exit(report.issues.length ? 1 : 0);
}

main().catch((error) => {
  console.error(error);
  process.exit(1);
});
