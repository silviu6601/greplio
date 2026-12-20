import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { sanitizeHtml, sanitizeText } from './sanitize-evidence.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

function walk(dir) {
  if (!fs.existsSync(dir)) {
    return [];
  }
  const out = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      out.push(...walk(full));
    } else {
      out.push(full);
    }
  }
  return out;
}

const target = process.argv[2]
  ? path.resolve(projectRoot, process.argv[2])
  : path.join(projectRoot, 'docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-closure');

if (!fs.existsSync(target)) {
  console.error(`Evidence directory not found: ${target}`);
  process.exit(2);
}

const sanitizedFiles = [];
for (const file of walk(target)) {
  if (!/\.(html?|md|txt|json)$/i.test(file)) {
    continue;
  }
  const raw = fs.readFileSync(file, 'utf8');
  const next = /\.html?$/i.test(file) ? sanitizeHtml(raw) : sanitizeText(raw);

  if (next !== raw) {
    fs.writeFileSync(file, next);
    sanitizedFiles.push(path.relative(projectRoot, file));
  }
}

// Rebuild the payload checksum inventory (ZIP entries belong in a sidecar).
const payloads = walk(target).filter((file) => !file.endsWith('.zip') && !file.endsWith('.sha256'));
const checksumLines = payloads
  .map((file) => {
    const digest = createHash('sha256').update(fs.readFileSync(file)).digest('hex');
    return `${digest}  ${path.relative(target, file)}`;
  })
  .sort()
  .join('\n');
fs.writeFileSync(path.join(target, 'checksums.sha256'), `${checksumLines}\n`);

console.log(`sanitized_files=${sanitizedFiles.length}`);
for (const file of sanitizedFiles) {
  console.log(`  ${file}`);
}
console.log('checksums rebuilt for', path.relative(projectRoot, target));
