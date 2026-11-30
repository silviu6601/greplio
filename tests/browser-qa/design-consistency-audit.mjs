/**
 * Shared design-system browser audit.
 *
 * Verifies 320/390/768/1440 layouts, accessible names, keyboard reachability,
 * visible focus, touch targets, contrast, one primary action, real interactions
 * (welcome → add location → validation → connect screen, and connect "Not now"),
 * preserved-customer dashboard consistency and the Admin AI Brain.
 *
 * Provider connection is not clicked (external action); its contract and
 * tenant isolation are covered by faked HTTP feature tests.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const OUT = path.join(ROOT, 'docs', 'ai-gbp-manager', 'screenshots');
const EVIDENCE = path.join(ROOT, 'docs', 'ai-gbp-manager', 'evidence');

function envValue(name) {
  const file = path.join(ROOT, '.env');
  if (!fs.existsSync(file)) return undefined;
  const line = fs.readFileSync(file, 'utf8').split(/\r?\n/).find((entry) => entry.startsWith(`${name}=`));
  return line ? line.slice(name.length + 1).trim() : undefined;
}

const BASE = (envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');

const PRESERVED = { email: envValue('PLAYWRIGHT_EMAIL'), password: envValue('PLAYWRIGHT_PASSWORD') };
const CONNECTED = {
  email: process.env.DESIGN_QA_CONNECTED_EMAIL,
  password: process.env.DESIGN_QA_CONNECTED_PASSWORD,
  tenant: process.env.DESIGN_QA_CONNECTED_TENANT,
  location: process.env.DESIGN_QA_CONNECTED_LOCATION,
};
const ADMIN = { email: process.env.DESIGN_QA_ADMIN_EMAIL, password: process.env.DESIGN_QA_ADMIN_PASSWORD };
const FRESH = JSON.parse(process.env.DESIGN_QA_FRESH_USERS || '[]');

const VIEWPORTS = [
  ['mobile-320', 320, 720],
  ['mobile-390', 390, 844],
  ['tablet-768', 768, 1024],
  ['desktop-1440', 1440, 1000],
];

const required = (condition, message) => {
  if (!condition) throw new Error(message);
};

async function login(page, email, password) {
  await page.context().clearCookies();
  await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded', timeout: 60000 });
  await page.waitForSelector('input[name="email"]', { state: 'visible', timeout: 30000 });
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('form button[type="submit"]').first().click();
  await page.waitForTimeout(3000);
  required(!page.url().includes('/login'), 'Login did not complete.');
}

function observePage(page, report) {
  page.on('console', (message) => {
    if (message.type() === 'error') report.consoleErrors.push(message.text().slice(0, 300));
  });
  page.on('pageerror', (error) => report.pageErrors.push(String(error.message || error).slice(0, 300)));
}

async function auditedPage(browser, width, height, report) {
  const context = await browser.newContext({ viewport: { width, height } });
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });
  const page = await context.newPage();
  observePage(page, report);

  return { context, page };
}

async function capture(page, name, viewport, url, report) {
  const before = report.consoleErrors.length + report.pageErrors.length;
  const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => null);
  await page.waitForTimeout(800);
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const status = response?.status() ?? 0;
  const file = path.join(OUT, `design-${viewport}-${name}.png`);
  await page.screenshot({ path: file, fullPage: false });
  const entry = {
    name,
    viewport,
    url,
    status,
    overflow,
    csp,
    errors: report.consoleErrors.length + report.pageErrors.length - before,
    screenshot: path.relative(ROOT, file),
  };
  report.pages.push(entry);
  if (status !== 200) report.issues.push(`${name}/${viewport}: HTTP ${status}`);
  if (overflow > 0) report.issues.push(`${name}/${viewport}: overflow ${overflow}px`);
  if (csp.length) report.issues.push(`${name}/${viewport}: CSP ${csp.length}`);
  if (entry.errors) report.issues.push(`${name}/${viewport}: errors ${entry.errors}`);
  return entry;
}

async function auditAccessibility(page, viewport, report, mode = 'light') {
  const result = await page.evaluate(() => {
    const parseOklch = (value) => {
      if (/\/\s*0(?:\.0+)?\s*\)/.test(value)) return null;
      const match = value.match(/oklch\(\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)/i);
      if (!match) return null;
      const [l, c, h] = match.slice(1).map(Number);
      const rad = (h * Math.PI) / 180;
      const a = c * Math.cos(rad);
      const b = c * Math.sin(rad);
      const l_ = l + 0.3963377774 * a + 0.2158037573 * b;
      const m_ = l - 0.1055613458 * a - 0.0638541728 * b;
      const s_ = l - 0.0894841775 * a - 1.291485548 * b;
      const lc = l_ ** 3;
      const mc = m_ ** 3;
      const sc = s_ ** 3;
      const lin = [
        4.0767416621 * lc - 3.3077115913 * mc + 0.2309699292 * sc,
        -1.2684380046 * lc + 2.6097574011 * mc - 0.3413193965 * sc,
        -0.0041960863 * lc - 0.7034186147 * mc + 1.707614701 * sc,
      ];
      const rgb = lin.map((v) => {
        const x = Math.max(0, Math.min(1, v));
        const encoded = x <= 0.0031308 ? 12.92 * x : 1.055 * x ** (1 / 2.4) - 0.055;
        return Math.round(Math.max(0, Math.min(1, encoded)) * 255);
      });
      return rgb;
    };
    const parseColor = (value) => {
      const rgb = value.match(/rgba?\(([^)]+)\)/);
      if (rgb) {
        const parts = rgb[1].split(',').map(Number);
        if (parts.length > 3 && parts[3] === 0) return null;
        return parts.slice(0, 3);
      }
      return parseOklch(value);
    };
    const luminance = ([r, g, b]) => {
      const f = (v) => {
        v /= 255;
        return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
      };
      return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
    };
    const ratio = (fg, bg) => {
      if (!fg || !bg) return null;
      const l1 = luminance(fg);
      const l2 = luminance(bg);
      return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
    };
    const background = (element) => {
      let node = element;
      while (node) {
        const color = parseColor(getComputedStyle(node).backgroundColor);
        if (color) return color;
        node = node.parentElement;
      }
      return [255, 255, 255];
    };

    const main = document.querySelector('main') || document.body;
    const bodyText = [...main.querySelectorAll('p')].find((p) => (p.textContent || '').trim().length > 30);
    const h1 = main.querySelector('h1');
    const primary = [...main.querySelectorAll('button')].find((b) => (b.textContent || '').includes('Add your first location'));
    const interactive = [...main.querySelectorAll('button, a')].filter((el) => el.offsetParent !== null);
    const unnamed = interactive.filter((el) => !(el.getAttribute('aria-label') || (el.textContent || '').trim()));

    return {
      isDark: document.documentElement.classList.contains('dark'),
      h1Count: main.querySelectorAll('h1').length,
      bodyContrast: bodyText ? ratio(parseColor(getComputedStyle(bodyText).color), background(bodyText)) : null,
      h1Contrast: h1 ? ratio(parseColor(getComputedStyle(h1).color), background(h1)) : null,
      primaryContrast: primary ? ratio(parseColor(getComputedStyle(primary).color), background(primary)) : null,
      primaryBackground: primary ? getComputedStyle(primary).backgroundColor : null,
      primaryText: primary ? getComputedStyle(primary).color : null,
      primaryHeight: primary ? primary.getBoundingClientRect().height : null,
      unnamedInteractive: unnamed.length,
      interacts: interactive.length,
    };
  });

  const scope = `welcome/${viewport}/${mode}`;
  if (result.h1Count !== 1) report.issues.push(`${scope}: expected one h1, found ${result.h1Count}`);
  if (result.unnamedInteractive) report.issues.push(`${scope}: ${result.unnamedInteractive} unnamed interactive elements`);
  if (result.bodyContrast !== null && result.bodyContrast < 4.5) report.issues.push(`${scope}: body contrast ${result.bodyContrast.toFixed(2)}`);
  if (result.h1Contrast !== null && result.h1Contrast < 3) report.issues.push(`${scope}: h1 contrast ${result.h1Contrast.toFixed(2)}`);
  if (result.primaryContrast !== null && result.primaryContrast < 4.5) report.issues.push(`${scope}: primary button contrast ${result.primaryContrast.toFixed(2)}`);
  if (result.primaryBackground !== 'rgb(0, 201, 181)') report.issues.push(`${scope}: primary button background ${result.primaryBackground}`);
  if (result.primaryHeight !== null && result.primaryHeight < 44) report.issues.push(`${scope}: primary target ${result.primaryHeight}px`);
  if (mode === 'dark' && !result.isDark) report.issues.push(`${scope}: dark mode did not apply`);

  report.accessibility.push({ viewport, mode, ...result });
  return result;
}

async function main() {
  required(PRESERVED.email && PRESERVED.password, 'Preserved customer credentials missing.');
  required(CONNECTED.email && CONNECTED.password && CONNECTED.tenant && CONNECTED.location, 'Connected QA customer missing.');
  required(ADMIN.email && ADMIN.password, 'Admin QA credentials missing.');
  required(FRESH.length === VIEWPORTS.length, 'One fresh QA customer is required per viewport.');

  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = { consoleErrors: [], pageErrors: [], pages: [], accessibility: [], interactions: [], issues: [] };
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  await context.addInitScript(() => {
    window.__cspViolations = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      window.__cspViolations.push(`${event.violatedDirective}: ${event.blockedURI}`);
    });
  });
  const page = await context.newPage();
  observePage(page, report);

  for (const [index, [viewport, width, height]] of VIEWPORTS.entries()) {
    const fresh = FRESH[index];
    await page.setViewportSize({ width, height });

    await page.context().clearCookies();
    await page.goto(BASE, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => null);
    await capture(page, 'home', viewport, BASE, report);
    await capture(page, 'login', viewport, `${BASE}/login`, report);
    await capture(page, 'register', viewport, `${BASE}/register`, report);

    await login(page, fresh.email, fresh.password);
    await capture(page, 'welcome', viewport, `${BASE}/dashboard/${fresh.tenant}/dashboard`, report);
    await auditAccessibility(page, viewport, report);

    // Keyboard reachability + visible focus for the primary action.
    let focused = false;
    for (let i = 0; i < 20; i++) {
      await page.keyboard.press('Tab');
      const text = await page.evaluate(() => (document.activeElement?.textContent || '').trim());
      if (text.includes('Add your first location')) {
        focused = true;
        break;
      }
    }
    if (!focused) report.issues.push(`welcome/${viewport}: primary action not keyboard reachable`);
    else {
      const focus = await page.evaluate(() => {
        const style = getComputedStyle(document.activeElement);
        return {
          focusVisible: document.activeElement.matches(':focus-visible'),
          outline: style.outlineStyle,
          outlineWidth: style.outlineWidth,
          outlineColor: style.outlineColor,
          shadow: style.boxShadow,
          background: style.backgroundColor,
        };
      });
      report.interactions.push({ viewport, action: 'primary action focus', result: focus });
      if (!focus.focusVisible || focus.outline === 'none' || parseFloat(focus.outlineWidth) < 2) {
        report.issues.push(`welcome/${viewport}: no visible focus indicator`);
      }
    }

    const primary = page.getByRole('button', { name: 'Add your first location' });
    await primary.hover();
    const hoverBackground = await primary.evaluate((element) => getComputedStyle(element).backgroundColor);
    report.interactions.push({ viewport, action: 'primary action hover', result: hoverBackground });
    if (hoverBackground === 'rgb(0, 201, 181)') {
      report.issues.push(`welcome/${viewport}: primary hover state did not change`);
    }
    await page.mouse.move(0, 0);

    if (['mobile-390', 'desktop-1440'].includes(viewport)) {
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'dark'));
      await capture(page, 'welcome-dark', viewport, `${BASE}/dashboard/${fresh.tenant}/dashboard`, report);
      await auditAccessibility(page, viewport, report, 'dark');
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'light'));
      await page.reload({ waitUntil: 'networkidle' });
    }

    await page.getByRole('button', { name: 'Add your first location' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    report.interactions.push({ viewport, action: 'welcome primary action', result: 'add-location page' });

    await capture(page, 'add-location', viewport, page.url(), report);
    if (await page.locator('#location-name').count()) {
      report.issues.push(`add-location/${viewport}: unnecessary manual location field is still visible`);
    }
    required(
      ((await page.textContent('body')) || '').includes('Find your business on Google'),
      'Google-first onboarding copy missing.',
    );

    await page.getByText('Not now', { exact: true }).click();
    await page.waitForURL(`**/dashboard/${fresh.tenant}/dashboard`, { timeout: 30000 });
    const resumedDashboard = (await page.textContent('body')) || '';
    required(resumedDashboard.includes('Finish adding a location'), 'Incomplete onboarding was not retained.');
    report.interactions.push({ viewport, action: 'onboarding Not now', result: 'resumable pending setup' });

    await page.getByRole('button', { name: 'Continue setup' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    report.interactions.push({ viewport, action: 'resume onboarding', result: 'same onboarding page' });

    await page.locator(`button[wire\\:click="mountAction('cancelOnboarding')"]`).click();
    const cancelDialog = page.locator('.fi-modal-window:visible');
    await cancelDialog.waitFor({ state: 'visible' });
    const cancelText = (await cancelDialog.textContent()) || '';
    required(cancelText.includes('keeps your Greplio workspace'), 'Cancel setup confirmation copy missing.');
    await cancelDialog.locator('button[type="submit"]').click();
    await page.waitForURL(`**/dashboard/${fresh.tenant}/dashboard`, { timeout: 30000 });
    const cancelledDashboard = (await page.textContent('body')) || '';
    required(!cancelledDashboard.includes('Finish adding a location'), 'Cancelled onboarding still appears.');
    report.interactions.push({ viewport, action: 'cancel onboarding', result: 'pending setup removed' });

    const connectedSession = await auditedPage(browser, width, height, report);
    const connectedPage = connectedSession.page;
    await login(connectedPage, CONNECTED.email, CONNECTED.password);
    await capture(
      connectedPage,
      'connect-google',
      viewport,
      `${BASE}/dashboard/${CONNECTED.tenant}/onboarding/google/${CONNECTED.location}`,
      report,
    );
    await connectedPage.getByText('Not now', { exact: true }).click({ timeout: 15000 });
    await connectedPage.waitForURL(`**/dashboard/${CONNECTED.tenant}/dashboard`, { timeout: 30000 });
    report.interactions.push({ viewport, action: 'connect Not now', result: 'dashboard' });
    await connectedSession.context.close();

    await login(page, PRESERVED.email, PRESERVED.password);
    await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle' });
    await capture(page, 'customer-dashboard', viewport, page.url(), report);

    await login(page, ADMIN.email, ADMIN.password);
    await capture(page, 'ai-brain', viewport, `${BASE}/admin/ai-brain`, report);
    const brain = (await page.textContent('body')) || '';
    required(brain.includes('Communication & engagement'), 'Communication module missing.');
    required(brain.includes('UI/UX & accessibility'), 'UI/UX module missing.');

    if (['mobile-390', 'desktop-1440'].includes(viewport)) {
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'dark'));
      await capture(page, 'ai-brain-dark', viewport, `${BASE}/admin/ai-brain`, report);
      const adminDark = await page.evaluate(() => document.documentElement.classList.contains('dark'));
      if (!adminDark) report.issues.push(`admin/${viewport}/dark: dark mode did not apply`);
      report.interactions.push({ viewport, action: 'admin dark mode', result: adminDark ? 'dark' : 'light' });
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'light'));
    }
  }

  await browser.close();
  report.generatedAt = new Date().toISOString();
  report.baseUrl = BASE;
  report.summary = {
    pages: report.pages.length,
    interactions: report.interactions.length,
    maxOverflow: Math.max(0, ...report.pages.map((entry) => entry.overflow)),
    consoleErrors: report.consoleErrors.length,
    pageErrors: report.pageErrors.length,
  };

  const reportFile = path.join(EVIDENCE, 'design-consistency-audit.json');
  fs.writeFileSync(reportFile, JSON.stringify(report, null, 2));
  console.log(JSON.stringify({ report: path.relative(ROOT, reportFile), ...report.summary, issues: report.issues }, null, 2));
  if (report.issues.length) process.exit(2);
}

main().catch((error) => {
  console.error('DESIGN_AUDIT_FAILED:', String(error.message || error));
  process.exit(1);
});
