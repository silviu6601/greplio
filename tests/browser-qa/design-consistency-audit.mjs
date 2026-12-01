/**
 * Shared design-system browser audit.
 *
 * Verifies 320/390/768/1440 layouts, accessible names, keyboard reachability,
 * visible focus, touch targets, contrast, one primary action, real interactions
 * (welcome → add location → Google connect → business selection),
 * and native SaaSykit/Filament colours across public, auth, dashboard and admin
 * surfaces in light and dark modes.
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

const BASE = (process.env.PLAYWRIGHT_BASE_URL || envValue('PLAYWRIGHT_BASE_URL') || 'https://dev.greplio.com')
  .replace(/\/login\/?$/, '')
  .replace(/\/$/, '');

const FIXTURE_FILE = process.env.DESIGN_QA_FILE;
const FILE_FIXTURES = FIXTURE_FILE && fs.existsSync(FIXTURE_FILE)
  ? JSON.parse(fs.readFileSync(FIXTURE_FILE, 'utf8'))
  : {};
const PRESERVED = {
  email: process.env.DESIGN_QA_PRESERVED_EMAIL || FILE_FIXTURES.preserved?.email || envValue('PLAYWRIGHT_EMAIL'),
  password: process.env.DESIGN_QA_PRESERVED_PASSWORD || FILE_FIXTURES.preserved?.password || envValue('PLAYWRIGHT_PASSWORD'),
};
const CONNECTED = {
  email: process.env.DESIGN_QA_CONNECTED_EMAIL || FILE_FIXTURES.connected?.email,
  password: process.env.DESIGN_QA_CONNECTED_PASSWORD || FILE_FIXTURES.connected?.password,
  tenant: process.env.DESIGN_QA_CONNECTED_TENANT || FILE_FIXTURES.connected?.tenant,
  location: process.env.DESIGN_QA_CONNECTED_LOCATION || FILE_FIXTURES.connected?.location,
};
const ADMIN = {
  email: process.env.DESIGN_QA_ADMIN_EMAIL || FILE_FIXTURES.admin?.email,
  password: process.env.DESIGN_QA_ADMIN_PASSWORD || FILE_FIXTURES.admin?.password,
};
const FRESH = process.env.DESIGN_QA_FRESH_USERS
  ? JSON.parse(process.env.DESIGN_QA_FRESH_USERS)
  : (FILE_FIXTURES.fresh || []);

const VIEWPORTS = [
  ['mobile-320', 320, 568],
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

async function setOnboardingChannels(page, channels) {
  const result = await page.evaluate(async (payload) => {
    const components = window.Livewire?.all?.() ?? [];
    const component = components.find((candidate) => {
      const name = candidate.name || '';
      return name.includes('AddLocation') || name.includes('ConnectGoogleBusiness');
    })
      ?? components[0];

    if (!component?.$wire) {
      return { ok: false, reason: 'Livewire component unavailable' };
    }

    const wire = component.$wire;
    const set = wire.set ?? wire.$set;

    if (typeof set !== 'function') {
      return { ok: false, reason: 'Livewire setter unavailable' };
    }

    await set.call(wire, 'channels', payload);

    return { ok: true };
  }, channels);

  await page.waitForTimeout(600);

  return result;
}

async function clearPendingOnboarding(page, tenant) {
  const dashboardUrl = `${BASE}/dashboard/${tenant}/dashboard`;
  await page.goto(dashboardUrl, { waitUntil: 'networkidle' });

  if (!((await page.textContent('body')) || '').includes('Setup in progress')) {
    return;
  }

  await page.getByRole('button', { name: 'Continue setup' }).click();
  await page.waitForURL('**/onboarding/location', { timeout: 30000 });
  await page.getByRole('button', { name: 'Manage setup' }).click();
  await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
  const dialog = page.locator('.fi-modal-window:visible');
  await dialog.waitFor({ state: 'visible' });
  await dialog.locator('button[type="submit"]').click();
  await page.waitForURL(dashboardUrl, { timeout: 30000 });
}

async function auditActionVisibility(page, selector, viewport, scope, report) {
  const measure = () => page.evaluate((actionSelector) => {
    const action = document.querySelector(actionSelector);
    const bar = document.querySelector('.greplio-action-bar');
    const flow = document.querySelector('.greplio-focused-flow');
    const actionRect = action?.getBoundingClientRect();
    const barRect = bar?.getBoundingClientRect();
    const flowPaddingBottom = flow ? parseFloat(getComputedStyle(flow).paddingBottom) : 0;

    return {
      actionVisible: actionRect !== undefined
        && actionRect.top >= 0
        && actionRect.bottom <= window.innerHeight
        && actionRect.width > 0
        && actionRect.height > 0,
      barVisible: barRect !== undefined
        && barRect.top >= 0
        && barRect.bottom <= window.innerHeight + 1
        && barRect.height > 0,
      contentClearsBar: flowPaddingBottom >= (barRect?.height ?? 0),
    };
  }, selector);

  await page.evaluate(() => window.scrollTo(0, 0));
  const beforeScroll = await measure();
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  await page.waitForTimeout(150);
  const afterScroll = await measure();
  await page.evaluate(() => window.scrollTo(0, 0));

  if (!beforeScroll.actionVisible || !beforeScroll.barVisible) {
    report.issues.push(`${scope}/${viewport}: primary action is not visible before scrolling`);
  }
  if (!afterScroll.actionVisible || !afterScroll.barVisible) {
    report.issues.push(`${scope}/${viewport}: primary action is not visible after scrolling`);
  }
  if (!beforeScroll.contentClearsBar) {
    report.issues.push(`${scope}/${viewport}: action bar can cover focused content`);
  }

  report.interactions.push({
    viewport,
    action: `${scope} primary visibility`,
    result: { beforeScroll, afterScroll },
  });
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

async function capture(page, name, viewport, url, report, navigate = true) {
  const before = report.consoleErrors.length + report.pageErrors.length;
  const response = navigate
    ? await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 }).catch(() => null)
    : null;
  await page.waitForTimeout(800);
  const overflow = await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth));
  const csp = await page.evaluate(() => window.__cspViolations || []);
  const status = navigate ? (response?.status() ?? 0) : 200;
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

async function auditNativeSurface(page, viewport, scope, report) {
  const result = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });
    const toRgb = (value) => {
      if (!value || value === 'transparent') return null;
      context.clearRect(0, 0, 1, 1);
      context.fillStyle = 'rgba(0, 0, 0, 0)';
      context.fillStyle = value;
      context.fillRect(0, 0, 1, 1);
      const pixel = [...context.getImageData(0, 0, 1, 1).data];
      return pixel[3] === 0 ? null : pixel.slice(0, 3);
    };
    const visibleInteractive = [...document.querySelectorAll('a, button, input, select, textarea, [role="menuitem"]')]
      .filter((element) => element.offsetParent !== null);
    const declarations = visibleInteractive.flatMap((element) => {
      const style = getComputedStyle(element);
      return [
        style.color,
        style.backgroundColor,
        style.borderColor,
        style.outlineColor,
      ];
    });

    const labeledButtons = [...new Set(document.querySelectorAll('button, .fi-btn, .button-link'))]
      .filter((element) => element.offsetParent !== null)
      .filter((element) => (element.textContent || '').trim().length > 0);
    const nonBoldButtons = labeledButtons.filter((element) => {
      const weight = getComputedStyle(element).fontWeight;
      return weight !== '700' && weight !== 'bold';
    });

    return {
      primaryToken: getComputedStyle(document.documentElement).getPropertyValue('--color-primary-500').trim(),
      customTurquoiseElements: declarations.filter((value) => {
        const rgb = toRgb(value);
        return rgb?.[0] === 0 && rgb?.[1] === 201 && rgb?.[2] === 181;
      }).length,
      labeledButtons: labeledButtons.length,
      nonBoldButtons: nonBoldButtons.length,
    };
  });

  const adminScope = scope.startsWith('ai-brain/');
  const dashboardScope = scope.startsWith('welcome/');
  const expectedPrimaryToken = adminScope
    ? 'oklch(0.68270588235294 0.17009090909091 291.246)'
    : '#6f27e5';

  if (result.primaryToken !== expectedPrimaryToken) {
    report.issues.push(`${scope}/${viewport}: native primary token is ${result.primaryToken || 'missing'}`);
  }
  if (dashboardScope && !result.customTurquoiseElements) {
    report.issues.push(`${scope}/${viewport}: customer action teal is missing`);
  }
  if (!dashboardScope && result.customTurquoiseElements) {
    report.issues.push(`${scope}/${viewport}: custom turquoise found on ${result.customTurquoiseElements} controls`);
  }
  if (result.nonBoldButtons) {
    report.issues.push(`${scope}/${viewport}: ${result.nonBoldButtons} labeled buttons are not bold`);
  }

  report.nativeSurfaces.push({ viewport, scope, ...result });
}

async function auditAccessibility(page, viewport, report, mode = 'light') {
  const result = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });
    const parseColor = (value) => {
      if (!value || value === 'transparent') return null;
      context.clearRect(0, 0, 1, 1);
      context.fillStyle = 'rgba(0, 0, 0, 0)';
      context.fillStyle = value;
      context.fillRect(0, 0, 1, 1);
      const pixel = [...context.getImageData(0, 0, 1, 1).data];
      return pixel[3] === 0 ? null : pixel.slice(0, 3);
    };
    const cssColor = (value) => {
      const rgb = parseColor(value);
      return rgb ? `rgb(${rgb.join(', ')})` : null;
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
    const primary = [...main.querySelectorAll('button')].find((b) => (b.textContent || '').includes('Connect Google Business Profile'));
    const primaryIcon = primary?.querySelector('.fi-icon');
    const actionText = document.querySelector('.greplio-action-text');
    const actionIcon = document.querySelector('.greplio-action-icon');
    const interactive = [...main.querySelectorAll('button, a')].filter((el) => el.offsetParent !== null);
    const unnamed = interactive.filter((el) => !(el.getAttribute('aria-label') || (el.textContent || '').trim()));

    return {
      isDark: document.documentElement.classList.contains('dark'),
      h1Count: main.querySelectorAll('h1').length,
      bodyContrast: bodyText ? ratio(parseColor(getComputedStyle(bodyText).color), background(bodyText)) : null,
      h1Contrast: h1 ? ratio(parseColor(getComputedStyle(h1).color), background(h1)) : null,
      primaryContrast: primary ? ratio(parseColor(getComputedStyle(primary).color), background(primary)) : null,
      primaryBackground: primary ? cssColor(getComputedStyle(primary).backgroundColor) : null,
      primaryText: primary ? cssColor(getComputedStyle(primary).color) : null,
      primaryIconColor: primaryIcon ? cssColor(getComputedStyle(primaryIcon).color) : null,
      primaryHeight: primary ? primary.getBoundingClientRect().height : null,
      actionTextColor: actionText ? cssColor(getComputedStyle(actionText).color) : null,
      actionIconColor: actionIcon ? cssColor(getComputedStyle(actionIcon).color) : null,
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
  const expectedPrimary = 'rgb(0, 201, 181)';
  if (result.primaryBackground !== expectedPrimary) report.issues.push(`${scope}: primary button background ${result.primaryBackground}`);
  if (result.primaryText !== 'rgb(0, 48, 45)') report.issues.push(`${scope}: primary button text ${result.primaryText}`);
  if (result.primaryIconColor !== result.primaryText) report.issues.push(`${scope}: primary icon ${result.primaryIconColor}`);
  if (result.primaryHeight !== null && result.primaryHeight < 44) report.issues.push(`${scope}: primary target ${result.primaryHeight}px`);
  const expectedAccentText = mode === 'dark' ? 'rgb(92, 248, 229)' : 'rgb(0, 123, 112)';
  if (result.actionTextColor !== null && result.actionTextColor !== expectedAccentText) {
    report.issues.push(`${scope}: action text ${result.actionTextColor}`);
  }
  if (result.actionIconColor !== expectedAccentText) report.issues.push(`${scope}: action icon ${result.actionIconColor}`);
  if (mode === 'dark' && !result.isDark) report.issues.push(`${scope}: dark mode did not apply`);

  report.accessibility.push({ viewport, mode, ...result });
  return result;
}

async function auditPrimaryFocus(page, viewport, report, mode) {
  let focused = false;
  for (let i = 0; i < 20; i++) {
    await page.keyboard.press('Tab');
    const text = await page.evaluate(() => (document.activeElement?.textContent || '').trim());
    if (text.includes('Connect Google Business Profile')) {
      focused = true;
      break;
    }
  }

  if (!focused) {
    report.issues.push(`${mode}/welcome/${viewport}: primary action not keyboard reachable`);
    return;
  }

  const focus = await page.evaluate(() => {
    const style = getComputedStyle(document.activeElement);
    return {
      focusVisible: document.activeElement.matches(':focus-visible'),
      outline: style.outlineStyle,
      outlineWidth: style.outlineWidth,
      outlineColor: style.outlineColor,
      ringShadow: style.getPropertyValue('--tw-ring-shadow'),
      background: style.backgroundColor,
    };
  });

  report.interactions.push({ viewport, action: `${mode} primary action focus`, result: focus });
  const hasOutline = focus.outline !== 'none' && parseFloat(focus.outlineWidth) >= 2;
  const hasRing = focus.ringShadow && focus.ringShadow !== '0 0 #0000';
  if (!focus.focusVisible || (!hasOutline && !hasRing)) {
    report.issues.push(`${mode}/welcome/${viewport}: no visible focus indicator`);
  }
}

async function auditPrimaryHoverAndDisabled(page, viewport, report, mode) {
  const primary = page.getByRole('button', { name: 'Connect Google Business Profile' });
  await primary.hover();
  await page.waitForTimeout(150);
  const hoverBackground = await primary.evaluate((element) => {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.fillStyle = getComputedStyle(element).backgroundColor;
    context.fillRect(0, 0, 1, 1);
    return `rgb(${[...context.getImageData(0, 0, 1, 1).data].slice(0, 3).join(', ')})`;
  });
  report.interactions.push({ viewport, action: `${mode} primary action hover`, result: hoverBackground });
  const expectedHover = mode === 'dark' ? 'rgb(18, 231, 212)' : 'rgb(92, 248, 229)';
  if (hoverBackground !== expectedHover) {
    report.issues.push(`${mode}/welcome/${viewport}: primary hover background ${hoverBackground}`);
  }

  await page.mouse.down();
  await page.waitForTimeout(75);
  const activeBackground = await primary.evaluate((element) => {
    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.fillStyle = getComputedStyle(element).backgroundColor;
    context.fillRect(0, 0, 1, 1);
    return `rgb(${[...context.getImageData(0, 0, 1, 1).data].slice(0, 3).join(', ')})`;
  });
  report.interactions.push({ viewport, action: `${mode} primary action active`, result: activeBackground });
  if (activeBackground !== expectedHover) {
    report.issues.push(`${mode}/welcome/${viewport}: primary active background ${activeBackground}`);
  }
  await page.mouse.move(0, 0);
  await page.mouse.up();

  await primary.evaluate((element) => {
    element.setAttribute('disabled', 'disabled');
  });
  await page.waitForTimeout(100);
  const disabledState = await primary.evaluate((element) => {
    const style = getComputedStyle(element);
    return {
      opacity: style.opacity,
      cursor: style.cursor,
      fontWeight: style.fontWeight,
    };
  });
  await primary.evaluate((element) => {
    element.removeAttribute('disabled');
  });
  report.interactions.push({ viewport, action: `${mode} primary action disabled`, result: disabledState });
  if (parseFloat(disabledState.opacity) >= 1 || disabledState.cursor !== 'default') {
    report.issues.push(`${mode}/welcome/${viewport}: primary disabled state is not distinguishable`);
  }
}

async function main() {
  required(PRESERVED.email && PRESERVED.password, 'Preserved customer credentials missing.');
  required(CONNECTED.email && CONNECTED.password && CONNECTED.tenant && CONNECTED.location, 'Connected QA customer missing.');
  required(ADMIN.email && ADMIN.password, 'Admin QA credentials missing.');
  required(FRESH.length === VIEWPORTS.length, 'One fresh QA customer is required per viewport.');

  fs.mkdirSync(OUT, { recursive: true });
  fs.mkdirSync(EVIDENCE, { recursive: true });

  const report = {
    consoleErrors: [],
    pageErrors: [],
    pages: [],
    accessibility: [],
    nativeSurfaces: [],
    interactions: [],
    contrastObservations: [],
    issues: [],
  };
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
    await auditNativeSurface(page, viewport, 'home/light', report);
    await capture(page, 'login', viewport, `${BASE}/login`, report);
    await auditNativeSurface(page, viewport, 'login/light', report);
    await capture(page, 'register', viewport, `${BASE}/register`, report);
    await auditNativeSurface(page, viewport, 'register/light', report);

    if (['mobile-390', 'desktop-1440'].includes(viewport)) {
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'dark'));
      await capture(page, 'home-dark', viewport, BASE, report);
      await auditNativeSurface(page, viewport, 'home/dark', report);
      await capture(page, 'login-dark', viewport, `${BASE}/login`, report);
      await auditNativeSurface(page, viewport, 'login/dark', report);
      await capture(page, 'register-dark', viewport, `${BASE}/register`, report);
      await auditNativeSurface(page, viewport, 'register/dark', report);
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'light'));
    }

    await login(page, fresh.email, fresh.password);
    await clearPendingOnboarding(page, fresh.tenant);
    await capture(page, 'welcome', viewport, `${BASE}/dashboard/${fresh.tenant}/dashboard`, report);
    await auditNativeSurface(page, viewport, 'welcome/light', report);
    await auditAccessibility(page, viewport, report);

    await auditPrimaryFocus(page, viewport, report, 'light');
    await auditPrimaryHoverAndDisabled(page, viewport, report, 'light');

    if (['mobile-390', 'desktop-1440'].includes(viewport)) {
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'dark'));
      await capture(page, 'welcome-dark', viewport, `${BASE}/dashboard/${fresh.tenant}/dashboard`, report);
      await auditNativeSurface(page, viewport, 'welcome/dark', report);
      await auditAccessibility(page, viewport, report, 'dark');
      await auditPrimaryFocus(page, viewport, report, 'dark');
      await auditPrimaryHoverAndDisabled(page, viewport, report, 'dark');
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'light'));
      await page.reload({ waitUntil: 'networkidle' });
    }

    required(await page.getByRole('button', { name: 'Connect Google Business Profile' }).count(), 'Welcome direct Google action is missing.');
    report.interactions.push({ viewport, action: 'welcome primary action', result: 'direct Google action present' });

    await capture(page, 'add-location', viewport, `${BASE}/dashboard/${fresh.tenant}/onboarding/location`, report);
    if (await page.locator('#location-name').count()) {
      report.issues.push(`add-location/${viewport}: unnecessary manual location field is still visible`);
    }
    const onboardingCopy = (await page.textContent('body')) || '';
    required(onboardingCopy.includes('Connect Google Business Profile'), 'Connect heading missing.');
    required(onboardingCopy.includes('bundle.social'), 'Provider transparency copy missing.');
    required(!onboardingCopy.includes('Step 1 of 2'), 'Unnecessary step indicator is visible.');
    required(onboardingCopy.includes('Finish later'), 'Finish later action missing.');
    required(!onboardingCopy.includes("I've finished signing in"), 'Premature manual connection check is visible.');

    const onboardingSectionCount = await page.locator('main .fi-section').count();
    if (onboardingSectionCount !== 0) {
      report.issues.push(`add-location/${viewport}: found ${onboardingSectionCount} nested card sections`);
    }
    if (await page.locator('main h1').count() !== 1) {
      report.issues.push(`add-location/${viewport}: expected one visible page heading`);
    }
    if (await page.locator('#fi-main-sidebar:visible').count()) {
      report.issues.push(`add-location/${viewport}: sidebar is visible during focused onboarding`);
    }

    const focusLayout = await page.evaluate(() => {
      const flow = document.querySelector('main .greplio-focused-flow');
      const heading = flow?.querySelector('h1');
      const primary = flow?.querySelector('button[aria-label="Connect Google Business Profile"]');
      const flowRect = flow?.getBoundingClientRect();
      const headingRect = heading?.getBoundingClientRect();
      const primaryRect = primary?.getBoundingClientRect();

      return {
        flowWidth: flowRect?.width ?? 0,
        headingOffset: headingRect && flowRect ? Math.abs(headingRect.left - flowRect.left) : null,
        primaryWidth: primaryRect?.width ?? 0,
        primaryHeight: primaryRect?.height ?? 0,
      };
    });
    if (focusLayout.headingOffset === null || focusLayout.headingOffset > 2) {
      report.issues.push(`add-location/${viewport}: heading is not left aligned with the flow`);
    }
    if (width <= 390 && focusLayout.primaryWidth < focusLayout.flowWidth - 2) {
      report.issues.push(`add-location/${viewport}: primary action is not full width`);
    }
    if (focusLayout.primaryHeight < 44) {
      report.issues.push(`add-location/${viewport}: primary action is below 44px`);
    }
    if (width >= 768 && focusLayout.flowWidth > 800) {
      report.issues.push(`add-location/${viewport}: reading width is too wide`);
    }
    await auditActionVisibility(
      page,
      'button[aria-label="Connect Google Business Profile"]',
      viewport,
      'add-location',
      report,
    );

    const channelFixture = [
      { id: 'google_main', name: 'Greplio Main Street', address: '10 Main Street', avatar_url: null },
      { id: 'google_riverside', name: 'Greplio Riverside', address: '25 River Road', avatar_url: null },
      { id: 'google_north', name: 'Greplio North', address: '8 North Avenue', avatar_url: null },
    ];
    const selectionState = await setOnboardingChannels(page, channelFixture);
    if (!selectionState.ok) {
      report.issues.push(`business-selection/${viewport}: ${selectionState.reason}`);
    } else {
      required(
        ((await page.textContent('body')) || '').includes('Which business should I manage?'),
        'Business selection step did not render.',
      );
      await capture(page, 'business-selection', viewport, page.url(), report, false);
      if (await page.locator('main h1').count() !== 1) {
        report.issues.push(`business-selection/${viewport}: expected one page heading`);
      }

      const radios = page.locator('input[type="radio"].fi-radio-input');
      if (await radios.count() !== channelFixture.length) {
        report.issues.push(`business-selection/${viewport}: expected ${channelFixture.length} radios`);
      }
      const optionHeights = await page.locator('label').evaluateAll((labels) => labels
        .filter((label) => label.querySelector('input[type="radio"]'))
        .map((label) => label.getBoundingClientRect().height));
      if (optionHeights.some((height) => height < 44)) {
        report.issues.push(`business-selection/${viewport}: business option below 44px`);
      }
      const addSelected = page.locator('button').filter({ hasText: 'Add location' }).first();
      if (!(await addSelected.isDisabled())) {
        report.issues.push(`business-selection/${viewport}: ambiguous business is preselected`);
      }
      await radios.first().focus();
      await page.keyboard.press('ArrowDown');
      await page.waitForTimeout(300);
      const selectedRadioIndex = await radios.evaluateAll((inputs) => inputs.findIndex((input) => input.checked));
      if (selectedRadioIndex < 0) {
        report.issues.push(`business-selection/${viewport}: keyboard selection did not choose a business`);
      }
      if (await addSelected.isDisabled()) {
        report.issues.push(`business-selection/${viewport}: explicit selection does not enable confirmation`);
      }
      await auditActionVisibility(
        page,
        '.greplio-action-bar button',
        viewport,
        'business-selection',
        report,
      );
      if (viewport === 'mobile-390') {
        await page.setViewportSize({ width: 390, height: 500 });
        await auditActionVisibility(
          page,
          '.greplio-action-bar button',
          'mobile-390-short',
          'business-selection',
          report,
        );
        await page.setViewportSize({ width: 390, height: 844 });

        const longChannels = Array.from({ length: 9 }, (_, index) => ({
          id: `google_long_${index + 1}`,
          name: `Long List Business ${index + 1}`,
          address: `${index + 1} Long List Avenue`,
          avatar_url: null,
        }));
        const longListState = await setOnboardingChannels(page, longChannels);
        if (!longListState.ok) {
          report.issues.push(`business-selection-long/${viewport}: ${longListState.reason}`);
        } else {
          required(
            ((await page.textContent('body')) || '').includes('Search businesses'),
            'Long business list search is missing.',
          );
          if (!(await addSelected.isDisabled())) {
            report.issues.push(`business-selection-long/${viewport}: stale selection remained active`);
          }
          await capture(page, 'business-selection-long', viewport, page.url(), report, false);
        }
      }
      report.interactions.push({ viewport, action: 'select Google business', result: 'keyboard radio selection enabled confirmation' });
    }

    await page.goto(`${BASE}/dashboard/${fresh.tenant}/dashboard`, { waitUntil: 'networkidle' });
    const resumedDashboard = (await page.textContent('body')) || '';
    required(resumedDashboard.includes('Setup in progress'), 'Incomplete onboarding was not retained.');
    report.interactions.push({ viewport, action: 'onboarding finish later', result: 'resumable pending setup' });

    await page.getByRole('button', { name: 'Continue setup' }).click();
    await page.waitForURL('**/onboarding/location', { timeout: 30000 });
    report.interactions.push({ viewport, action: 'resume onboarding', result: 'same onboarding page' });

    await page.getByRole('button', { name: 'Manage setup' }).click();
    await page.getByRole('menuitem', { name: 'Cancel setup' }).click();
    const cancelDialog = page.locator('.fi-modal-window:visible');
    await cancelDialog.waitFor({ state: 'visible' });
    const cancelText = (await cancelDialog.textContent()) || '';
    required(cancelText.includes('keeps your Greplio workspace'), 'Cancel setup confirmation copy missing.');
    await cancelDialog.locator('button[type="submit"]').click();
    await page.waitForURL(`**/dashboard/${fresh.tenant}/dashboard`, { timeout: 30000 });
    const cancelledDashboard = (await page.textContent('body')) || '';
    required(!cancelledDashboard.includes('Setup in progress'), 'Cancelled onboarding still appears.');
    required(cancelledDashboard.includes('Connect Google Business Profile'), 'Empty welcome state was not restored.');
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
    const reconnectCopy = (await connectedPage.textContent('body')) || '';
    required(reconnectCopy.includes('Connect Google Business Profile'), 'Reconnect connection step missing.');
    required(reconnectCopy.includes('bundle.social'), 'Reconnect provider transparency copy missing.');
    required(!reconnectCopy.includes('Step 1 of 2'), 'Reconnect step indicator should not be shown.');
    await auditActionVisibility(
      connectedPage,
      'button[aria-label="Connect Google Business Profile"]',
      viewport,
      'connect-google',
      report,
    );

    const reconnectSelection = await setOnboardingChannels(connectedPage, [
      { id: 'design_google_connected', name: 'Design Connected Business', address: '42 Verified Avenue', avatar_url: null },
      { id: 'google_new_business', name: 'Design New Business', address: '18 New Street', avatar_url: null },
    ]);
    if (!reconnectSelection.ok) {
      report.issues.push(`connect-business-selection/${viewport}: ${reconnectSelection.reason}`);
    } else {
      await capture(connectedPage, 'connect-business-selection', viewport, connectedPage.url(), report, false);
      const duplicateInput = connectedPage.locator('#google-business-channel-design_google_connected');
      if (!(await duplicateInput.isDisabled())) {
        report.issues.push(`connect-business-selection/${viewport}: already connected business remains selectable`);
      }
    }

    await connectedPage.getByText('Finish later', { exact: true }).first().click({ timeout: 15000 });
    await connectedPage.waitForURL(`**/dashboard/${CONNECTED.tenant}/dashboard`, { timeout: 30000 });
    await capture(connectedPage, 'locations', viewport, connectedPage.url(), report);
    if (await connectedPage.locator('main h1').count() !== 1) {
      report.issues.push(`locations/${viewport}: expected one page heading`);
    }
    const locationsLayout = await connectedPage.evaluate(() => {
      const flow = document.querySelector('main .greplio-locations-flow');
      const businessName = [...document.querySelectorAll('main p')]
        .find((element) => element.textContent.trim() === 'Design Connected Business');
      return {
        maxWidth: flow ? getComputedStyle(flow).maxWidth : null,
        businessNameFontSize: businessName ? parseFloat(getComputedStyle(businessName).fontSize) : 0,
        bodyText: document.querySelector('main')?.textContent || '',
      };
    });
    if (locationsLayout.maxWidth !== 'none') {
      report.issues.push(`locations/${viewport}: unexpected narrow max width ${locationsLayout.maxWidth}`);
    }
    if (locationsLayout.businessNameFontSize < 16) {
      report.issues.push(`locations/${viewport}: business name text is too small`);
    }
    if ((locationsLayout.bodyText.match(/Springfield/g) || []).length !== 1) {
      report.issues.push(`locations/${viewport}: address repeats locality information`);
    }
    required(
      await connectedPage.getByRole('button', { name: /Manage location/ }).count(),
      `locations/${viewport}: labelled Manage location action missing`,
    );

    const connectedRow = connectedPage.locator('li').filter({ hasText: 'Design Connected Business' });
    if (await connectedRow.count()) {
      const manageTrigger = connectedRow.getByRole('button', { name: /Manage location/ });
      if (await manageTrigger.locator('svg').count() < 2) {
        report.issues.push(`locations-actions/${viewport}: settings and chevron icons are required`);
      }
      if (width <= 390) {
        const widths = await Promise.all([
          manageTrigger.evaluate((element) => element.getBoundingClientRect().width),
          connectedRow.evaluate((element) => element.getBoundingClientRect().width),
        ]);
        if (widths[0] < widths[1] - 40) {
          report.issues.push(`locations-actions/${viewport}: Manage location is not full width`);
        }
      }
      await manageTrigger.click();
      await connectedPage.getByRole('menu').waitFor({ state: 'visible' });
      const menuText = (await connectedPage.getByRole('menu').textContent()) || '';
      if (await connectedPage.getByRole('menu').locator('.fi-dropdown-list').count() < 2) {
        report.issues.push(`locations-actions/${viewport}: destructive actions are not separated`);
      }
      for (const label of ['Manage access', 'Disconnect Google', 'Remove location']) {
        required(menuText.includes(label), `Location actions menu is missing ${label}.`);
      }
      required(!menuText.includes('Reconnect Google'), 'Reconnect is shown for a healthy connection.');
      const menuGeometry = await connectedPage.getByRole('menu').evaluate((element) => {
        const rect = element.getBoundingClientRect();
        return { left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom, width: innerWidth, height: innerHeight };
      });
      if (menuGeometry.left < 0 || menuGeometry.right > menuGeometry.width || menuGeometry.top < 0 || menuGeometry.bottom > menuGeometry.height) {
        report.issues.push(`locations-actions/${viewport}: menu exceeds the viewport`);
      }
      await capture(connectedPage, 'locations-actions', viewport, connectedPage.url(), report, false);

      await connectedPage.getByRole('menuitem', { name: 'Remove location' }).click();
      const removeDialog = connectedPage.locator('.fi-modal-window:visible');
      await removeDialog.waitFor({ state: 'visible' });
      required(
        ((await removeDialog.textContent()) || '').includes('does not delete its public Google Business Profile'),
        'Removal confirmation does not explain the Google profile boundary.',
      );
      await removeDialog.getByText('Cancel', { exact: true }).click();

      report.interactions.push({
        viewport,
        action: 'location contextual actions',
        result: 'authorized actions in one menu; removal confirmation canceled safely',
      });
    }

    report.interactions.push({ viewport, action: 'connect finish later', result: 'dashboard locations list' });
    await connectedSession.context.close();

    await login(page, PRESERVED.email, PRESERVED.password);
    await page.goto(`${BASE}/dashboard`, { waitUntil: 'networkidle' });
    await capture(page, 'customer-dashboard', viewport, page.url(), report);

    await login(page, ADMIN.email, ADMIN.password);
    await capture(page, 'ai-brain', viewport, `${BASE}/admin/ai-brain`, report);
    await auditNativeSurface(page, viewport, 'ai-brain/light', report);
    const brain = (await page.textContent('body')) || '';
    required(brain.includes('Communication & engagement'), 'Communication module missing.');
    required(brain.includes('UI/UX & accessibility'), 'UI/UX module missing.');

    if (['mobile-390', 'desktop-1440'].includes(viewport)) {
      await page.evaluate(() => localStorage.setItem('filament:theme:mode', 'dark'));
      await capture(page, 'ai-brain-dark', viewport, `${BASE}/admin/ai-brain`, report);
      await auditNativeSurface(page, viewport, 'ai-brain/dark', report);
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
