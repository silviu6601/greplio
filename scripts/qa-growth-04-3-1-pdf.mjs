import { chromium } from '@playwright/test';
import path from 'node:path';

const root = process.cwd();
const file = path.join(root, 'public/growth-04-3-1-evidence/index.html');
const browser = await chromium.launch();
const page = await browser.newPage();
await page.goto(`file://${file}`, { waitUntil: 'load' });
await page.pdf({ path: path.join(root, 'public/growth-04-3-1-evidence/report.pdf'), format: 'A4', printBackground: true });
await browser.close();
console.log('PDF written');
