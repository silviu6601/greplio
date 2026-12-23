#!/usr/bin/env node

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const publicRoot = path.join(root, 'public');
const sourcePath = path.join(publicRoot, 'design-v2-2-3-vlad-growth-report', 'index.html');
const targetPath = path.join(publicRoot, 'design-v3-0-1-vlad-growth-report', 'index.html');

const sourceHtml = fs.readFileSync(sourcePath, 'utf8');
const gridsMatch = sourceHtml.match(/const GRIDS = (\[[\s\S]*?\]);/);
if (!gridsMatch) {
  throw new Error('Could not read the retained V2.2.3 GRIDS block.');
}

const targetHtml = fs.readFileSync(targetPath, 'utf8');
const targetMatch = targetHtml.match(/const GRIDS = (\[[\s\S]*?\]);/);
if (!targetMatch) {
  throw new Error('V3.0.1 report does not contain a GRIDS block.');
}

fs.writeFileSync(targetPath, targetHtml.replace(targetMatch[0], `const GRIDS = ${gridsMatch[1]};`), 'utf8');
console.log('Injected retained 10x10 GRIDS into design-v3-0-1-vlad-growth-report/index.html');
