import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');
const nearDupRmse = Number(process.env.QA_NEAR_DUP_RMSE || 0.01);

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

function sha256(filePath) {
  return createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
}

function run(cmd, args) {
  const result = spawnSync(cmd, args, {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
    maxBuffer: 64 * 1024 * 1024,
  });
  return {
    ok: result.status === 0,
    output: result.stdout?.trim() || '',
    error: result.stderr?.trim() || '',
  };
}

function visibleText(filePath) {
  if (!/\.(html?|htm)$/i.test(filePath)) {
    return '';
  }
  let html = fs.readFileSync(filePath, 'utf8');
  html = html
    .replace(/<script[\s\S]*?<\/script>/gi, ' ')
    .replace(/<style[\s\S]*?<\/style>/gi, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/&amp;/g, '&')
    .replace(/&quot;/g, '"')
    .replace(/&#0?39;|&apos;/g, "'")
    .replace(/&nbsp;/g, ' ')
    .replace(/&#\d+;/g, ' ');
  return html.replace(/\s+/g, ' ').trim();
}

function rel(filePath) {
  return path.relative(projectRoot, filePath);
}

function releaseCheckpointSection(evidenceDir) {
  const checkpoints = path.join(projectRoot, 'docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md');
  if (!fs.existsSync(checkpoints)) {
    return '';
  }

  const key = rel(evidenceDir).replaceAll(path.sep, '/');
  const shortKey = key.replace(/^docs\/ai-gbp-manager\//, '');
  const text = fs.readFileSync(checkpoints, 'utf8');
  const sections = text.split(/\n(?=## )/);
  const matching = sections.filter((section) => section.includes(key) || (shortKey !== key && section.includes(shortKey)));

  return matching.join('\n\n');
}

function findEvidenceDir() {
  const arg = process.argv[2];
  if (!arg) {
    console.error('qa:verify requires an evidence directory argument, for example:');
    console.error('  node tests/e2e/support/qa/evidence-verify.mjs docs/ai-gbp-manager/evidence/r2/2026-12-20-r2-closure');
    process.exit(2);
  }

  const candidate = path.resolve(projectRoot, arg);
  if (!fs.existsSync(candidate)) {
    console.error(`Evidence directory not found: ${arg}`);
    process.exit(2);
  }

  return candidate;
}

const evidenceDir = findEvidenceDir();
const files = walk(evidenceDir).filter((filePath) => !filePath.endsWith('.zip'));
const results = [];
let allowIdentical = [];
let allowNearIdentical = [];

function add(check) {
  results.push(check);
}

function fail(name, detail, filesRef = []) {
  add({ id: results.length + 1, name, status: 'fail', detail, files: filesRef.map(rel) });
}

function warn(name, detail, filesRef = []) {
  add({ id: results.length + 1, name, status: 'warn', detail, files: filesRef.map(rel) });
}

function pass(name, detail) {
  add({ id: results.length + 1, name, status: 'pass', detail, files: [] });
}

// 1. Manifest presence and referenced files.
const manifestPath = path.join(evidenceDir, 'manifest.json');
if (!fs.existsSync(manifestPath)) {
  fail('manifest_missing', 'No manifest.json found in evidence directory.', [evidenceDir]);
} else {
  let manifest;
  try {
    manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  } catch (error) {
    fail('manifest_invalid', `manifest.json is not valid JSON: ${error.message}`, [manifestPath]);
    manifest = null;
  }

  if (manifest) {
    const references = new Set();
    const collect = (value) => {
      if (Array.isArray(value)) {
        for (const item of value) {
          collect(item);
        }
      } else if (value && typeof value === 'object') {
        for (const [key, child] of Object.entries(value)) {
          if (key === 'evidence' && Array.isArray(child)) {
            for (const ref of child) {
              if (typeof ref === 'string' && ref) {
                references.add(ref);
              }
            }
          } else {
            collect(child);
          }
        }
      }
    };
    collect(manifest);
    allowIdentical = Array.isArray(manifest.allow_identical) ? manifest.allow_identical : [];
    allowNearIdentical = Array.isArray(manifest.allow_near_identical) ? manifest.allow_near_identical : [];

    const missing = [...references]
      .map((ref) => path.join(evidenceDir, ref.replace(/^\.\//, '')))
      .filter((full) => !fs.existsSync(full));
    if (missing.length) {
      fail('manifest_missing_files', `${missing.length} evidence file(s) referenced in manifest do not exist.`, missing);
    } else if (references.size) {
      pass('manifest_files_present', `${references.size} manifest-referenced evidence file(s) exist.`);
    }
  }
}

// 2. Checksum verification.
const checksumPath = path.join(evidenceDir, 'checksums.sha256');
if (!fs.existsSync(checksumPath)) {
  warn('checksums_missing', 'No checksums.sha256 file found; integrity could not be verified.', [evidenceDir]);
} else {
  const lines = fs.readFileSync(checksumPath, 'utf8').split(/\r?\n/).filter(Boolean);
  const mismatch = [];
  const missing = [];
  const archiveEntries = [];
  let verified = 0;
  for (const line of lines) {
    const match = line.match(/^([0-9a-f]{64})\s+(\S.+)$/i);
    if (!match) {
      continue;
    }
    const expected = match[1].toLowerCase();
    const file = path.resolve(evidenceDir, match[2].replace(/^\.\//, ''));
    if (/\.zip$/i.test(match[2].trim())) {
      archiveEntries.push(file);
      continue;
    }
    if (!fs.existsSync(file)) {
      missing.push(file);
      continue;
    }
    const actual = sha256(file);
    if (actual !== expected) {
      mismatch.push(file);
    } else {
      verified += 1;
    }
  }
  if (missing.length || mismatch.length) {
    fail(
      'checksum_failure',
      `${missing.length} checksum entry missing on disk, ${mismatch.length} digest mismatch(es).`,
      [...missing, ...mismatch],
    );
  }
  if (archiveEntries.length) {
    fail(
      'archive_checksum_in_inventory',
      `${archiveEntries.length} archive checksum entry belongs in a separate sidecar, not the payload checksum inventory, because it cannot be verified after extraction.`,
      archiveEntries,
    );
  }
  if (!missing.length && !mismatch.length && !archiveEntries.length) {
    pass('checksum_verified', `${verified} files verified against checksums.sha256.`);
  }
}

// 3. ZIP integrity.
const zips = files.filter((filePath) => filePath.endsWith('.zip'));
if (zips.length) {
  for (const zip of zips) {
    const check = run('unzip', ['-t', zip]);
    if (!check.ok) {
      fail('zip_integrity', `${rel(zip)} failed zip integrity check.`, [zip]);
    } else {
      pass('zip_integrity', `${rel(zip)} archive integrity passed.`);
    }
  }
}

// 4. Duplicate and near-identical screenshots.
const imageFiles = files.filter((filePath) => /\.(png|jpe?g|webp)$/i.test(filePath));
const byHash = new Map();
for (const image of imageFiles) {
  const digest = sha256(image);
  if (!byHash.has(digest)) {
    byHash.set(digest, []);
  }
  byHash.get(digest).push(image);
}
const exactDupes = [...byHash.values()].filter((group) => group.length > 1);
const pairAllowed = (a, b) => {
  const relA = rel(a);
  const relB = rel(b);
  return allowIdentical.some(
    (pair) =>
      Array.isArray(pair) &&
      pair.length === 2 &&
      ((relA.endsWith(pair[0]) && relB.endsWith(pair[1])) ||
        (relA.endsWith(pair[1]) && relB.endsWith(pair[0]))),
  );
};
const nearPairAllowed = (a, b) => {
  const relA = rel(a);
  const relB = rel(b);
  return allowNearIdentical.some(
    (pair) =>
      Array.isArray(pair) &&
      pair.length === 2 &&
      ((relA.endsWith(pair[0]) && relB.endsWith(pair[1])) ||
        (relA.endsWith(pair[1]) && relB.endsWith(pair[0]))),
  );
};
const unflaggedExactDupes = exactDupes.filter((group) => {
  for (let i = 0; i < group.length; i += 1) {
    for (let j = i + 1; j < group.length; j += 1) {
      if (!pairAllowed(group[i], group[j])) {
        return true;
      }
    }
  }
  return false;
});
if (unflaggedExactDupes.length) {
  fail(
    'duplicate_screenshot_bytes',
    `${unflaggedExactDupes.length} exact duplicate screenshot group(s) found that are not documented as legitimate identical states.`,
    unflaggedExactDupes.flat(),
  );
} else if (exactDupes.length) {
  pass(
    'duplicate_screenshot_bytes',
    `${exactDupes.length} identical screenshot group(s) found and documented as legitimate identical states.`,
  );
} else {
  pass('duplicate_screenshot_bytes', 'No byte-identical screenshots found.');
}

const nearDupes = [];
for (let i = 0; i < imageFiles.length; i += 1) {
  for (let j = i + 1; j < imageFiles.length; j += 1) {
    const a = imageFiles[i];
    const b = imageFiles[j];
    if (path.extname(a) !== path.extname(b)) {
      continue;
    }
    if (nearPairAllowed(a, b)) {
      continue;
    }
    const compare = run('magick', ['compare', '-metric', 'RMSE', a, b, 'null:']);
    const rmseMatch = `${compare.output} ${compare.error}`.match(/\(([\d.eE+-]+)\)/);
    if (rmseMatch) {
      const rmse = Number(rmseMatch[1]);
      if (rmse < nearDupRmse) {
        nearDupes.push({ a, b, rmse });
      }
    }
  }
}
if (nearDupes.length) {
  fail(
    'near_identical_screenshots',
    `${nearDupes.length} screenshot pair(s) are near-identical (RMSE < ${nearDupRmse}) yet are separate evidence files.`,
    nearDupes.flatMap((pair) => [pair.a, pair.b]),
  );
} else {
  pass('near_identical_screenshots', 'No near-identical screenshot pairs found.');
}

// 5. Test count reconciliation between claims and delivered logs.
const actualCounts = [];
for (const filePath of files) {
  if (!/\.(txt|log|md|json)$/i.test(filePath)) {
    continue;
  }
  const text = fs.readFileSync(filePath, 'utf8');
  for (const match of text.matchAll(/Tests:\s+(\d+).*?\((\d+) assertions\)/g)) {
    actualCounts.push({ tests: Number(match[1]), assertions: Number(match[2]), file: filePath });
  }
  for (const match of text.matchAll(/\bOK\s*\((\d+)\s+tests?,\s*(\d+)\s+assertions?\)/g)) {
    actualCounts.push({ tests: Number(match[1]), assertions: Number(match[2]), file: filePath });
  }
  for (const match of text.matchAll(/(\d+)\s+passed(?:\s+\(\d+(?:\.\d+)?s\))?/g)) {
    actualCounts.push({ tests: Number(match[1]), assertions: null, file: filePath });
  }
}

const claimDocuments = files
  .filter((filePath) => /\.(md|txt)$/i.test(filePath))
  .map((filePath) => ({ label: filePath, text: fs.readFileSync(filePath, 'utf8') }));
const checkpointSection = releaseCheckpointSection(evidenceDir);
if (checkpointSection !== '') {
  claimDocuments.push({ label: path.join(projectRoot, 'docs/ai-gbp-manager/RELEASE-CHECKPOINTS.md'), text: checkpointSection });
}

const claimedCounts = [];
for (const document of claimDocuments) {
  const text = document.text;
  for (const match of text.matchAll(/summary\s+(\d+)\/(\d+)/gi)) {
    claimedCounts.push({
      tests: Number(match[1]),
      assertions: Number(match[2]),
      file: document.label,
      context: text.slice(Math.max(0, match.index - 80), match.index + 80).replace(/\s+/g, ' '),
    });
  }
}

if (claimedCounts.length && actualCounts.length) {
  const mismatches = claimedCounts.filter(
    (claim) => !actualCounts.some((actual) => actual.tests === claim.tests && actual.assertions === claim.assertions),
  );
  if (mismatches.length) {
    fail(
      'test_count_mismatch',
      `${mismatches.length} claimed test/assertion count(s) do not match any delivered test log.`,
      mismatches.map((claim) => claim.file),
    );
  } else {
    pass('test_count_mismatch', 'All claimed test/assertion counts match a delivered log.');
  }
} else if (actualCounts.length) {
  pass('test_count_mismatch', `${actualCounts.length} delivered test log count(s) parsed; no explicit summary claim found.`);
} else {
  warn('test_count_mismatch', 'No delivered test log counts could be parsed from evidence.', [evidenceDir]);
}

// 6. Structural contradiction: failed/error profile read alongside current-profile claims.
const stateFiles = files.filter((filePath) => /sanitized-state\.json$/i.test(filePath));
const htmlFiles = files.filter((filePath) => /\.html?$/i.test(filePath));
for (const stateFile of stateFiles) {
  let state;
  try {
    state = JSON.parse(fs.readFileSync(stateFile, 'utf8'));
  } catch {
    continue;
  }
  const jsonText = JSON.stringify(state);
  const readFailed = /"connection_status"\s*:\s*"(error|failed|unavailable)"/i.test(jsonText) ||
    /"status"\s*:\s*"(error|failed)"/i.test(jsonText);
  if (!readFailed) {
    continue;
  }
  for (const htmlFile of htmlFiles) {
    const text = visibleText(htmlFile);
    const claimsCurrent = /reviewed the connected google profile/i.test(text) ||
      /currently verified/i.test(text) ||
      /verified on google/i.test(text);
    if (claimsCurrent) {
      fail(
        'failed_read_next_to_current_claims',
        'A failed/unavailable profile read is paired with wording that presents the profile as currently verified.',
        [stateFile, htmlFile],
      );
    }
  }
}

// 7. Duplicate recommendations that differ only by casing.
for (const htmlFile of htmlFiles) {
  const text = visibleText(htmlFile);
  const casingForms = new Map();
  for (const match of text.matchAll(/\bService:\s*([A-Za-z][A-Za-z'-]*(?:\s+[A-Za-z][A-Za-z'-]*){0,5})/g)) {
    const label = match[1].trim();
    const key = label.toLowerCase();
    const form = /^[A-Z][a-z]*(?:\s+[A-Z][a-z]*)*$/.test(label) ? 'title' : 'sentence';
    if (!casingForms.has(key)) {
      casingForms.set(key, new Set());
    }
    casingForms.get(key).add(form);
  }
  const casedDupes = [...casingForms.entries()]
    .filter(([, forms]) => forms.has('title') && forms.has('sentence'))
    .map(([key]) => key);
  if (casedDupes.length) {
    fail(
      'duplicate_cased_recommendations',
      `${casedDupes.length} recommendation(s) appear in both title-case and sentence-case, indicating duplicate content.`,
      [htmlFile],
    );
  }
}

// 8. Confirmed service still asking for confirmation.
for (const htmlFile of htmlFiles) {
  const text = visibleText(htmlFile);
  const offerings = new Set();
  for (const match of text.matchAll(/\b([A-Z][a-z]+(?:\s+[A-Z][a-z]+){1,3})\b/g)) {
    if (/water heater|repair|drain|plumbing|hvac|ac repair/i.test(match[1])) {
      offerings.add(match[1].toLowerCase());
    }
  }
  for (const offering of offerings) {
    const escaped = offering.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const needle = new RegExp(escaped, 'i');
    const occurrences = [...text.matchAll(new RegExp(escaped, 'gi'))].map((m) => m.index);
    let hasConfirmedContext = false;
    let hasConfirmAction = false;
    for (const index of occurrences) {
      const window = text.slice(Math.max(0, index - 240), index + 240);
      if (/\bconfirmed\b/i.test(window)) {
        hasConfirmedContext = true;
      }
      if (/\bconfirm\b(?!ed\b)/i.test(window)) {
        hasConfirmAction = true;
      }
    }
    if (hasConfirmedContext && hasConfirmAction) {
      fail(
        'confirmed_service_asks_confirmation',
        `"${offering}" is labelled confirmed while a confirmation action is still offered.`,
        [htmlFile],
      );
      break;
    }
  }
}

// 9. Approved state still offering duplicate preparation.
for (const htmlFile of htmlFiles) {
  if (/approved/i.test(path.basename(htmlFile))) {
    const text = visibleText(htmlFile);
    if (/prepare improvement/i.test(text) && /approved/i.test(text)) {
      fail(
        'approved_state_offers_preparation',
        'An approved-state page still offers "Prepare improvement" actions.',
        [htmlFile],
      );
    }
  }
}

// 10. Sensitive content scan.
const sensitivePatterns = [
  /-----BEGIN (RSA|EC|OPENSSH|PRIVATE) KEY-----/,
  /(sk|pk|rk|token|secret|password|api[_-]?key)\s*[:=]\s*["']?[A-Za-z0-9_\-]{24,}["']?/i,
  /eyJ[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,}/,
  // Populated CSRF tokens. A sanitized export keeps the field but replaces the
  // value with a fixed marker, so a non-empty value here is a real leak.
  /<meta[^>]+name=["']csrf-token["'][^>]+content=["'](?!\[REDACTED\])[^"'\s]+["']/i,
  /<input[^>]+name=["']_token["'][^>]+value=["'](?!\[REDACTED\])[^"'\s]+["']/i,
  // Serialized Livewire component state. The interactive page needs it, but a
  // public evidence export must not ship it.
  /wire:snapshot=["'](?!\[REDACTED\])[^"']+["']/i,
  /wire:effects=["'](?!\[REDACTED\])[^"']+["']/i,
  // Private development account identifiers.
  /tomtoe6600\s*@\s*gmail\.com/i,
  /[A-Za-z0-9._%+-]+@greplio\.test/i,
];
const sensitiveFiles = [];
for (const filePath of files) {
  if (!/\.(json|md|txt|html?|env|log)$/i.test(filePath)) {
    continue;
  }
  const text = fs.readFileSync(filePath, 'utf8');
  if (sensitivePatterns.some((pattern) => pattern.test(text))) {
    sensitiveFiles.push(filePath);
  }
}
if (sensitiveFiles.length) {
  fail('sensitive_content', `${sensitiveFiles.length} evidence file(s) may contain sensitive material.`, sensitiveFiles);
} else {
  pass('sensitive_content', 'No obvious credentials, keys or long tokens found in text evidence.');
}

const report = {
  generatedAt: new Date().toISOString(),
  evidenceDir: rel(evidenceDir),
  summary: {
    pass: results.filter((result) => result.status === 'pass').length,
    warn: results.filter((result) => result.status === 'warn').length,
    fail: results.filter((result) => result.status === 'fail').length,
  },
  checks: results,
};

const outDir = path.join(evidenceDir, 'qa-evidence-validation');
fs.mkdirSync(outDir, { recursive: true });
fs.writeFileSync(path.join(outDir, 'evidence-validation.json'), `${JSON.stringify(report, null, 2)}\n`);
fs.writeFileSync(
  path.join(outDir, 'evidence-validation.md'),
  `# Evidence validation report\n\nGenerated: ${report.generatedAt}\nEvidence: ${report.evidenceDir}\n\n` +
    `| # | Check | Status | Detail |\n|---|-------|--------|--------|\n` +
    results.map((r) => `| ${r.id} | ${r.name} | ${r.status} | ${r.detail} |`).join('\n') +
    '\n',
);

console.log(JSON.stringify(report, null, 2));
console.log('\n--- Evidence validation summary ---');
console.log(`pass=${report.summary.pass} warn=${report.summary.warn} fail=${report.summary.fail}`);
console.log(`report written to ${rel(path.join(outDir, 'evidence-validation.md'))}`);

const benchmarkMode = process.argv.includes('--benchmark');
if (benchmarkMode) {
  const benchmarksPath = path.join(__dirname, 'benchmarks.json');
  const benchmarkKey = rel(evidenceDir).replaceAll(path.sep, '/');
  let benchmarks = {};
  if (fs.existsSync(benchmarksPath)) {
    benchmarks = JSON.parse(fs.readFileSync(benchmarksPath, 'utf8'));
  }
  const expected = benchmarks[benchmarkKey];
  if (!Array.isArray(expected?.expected_failures)) {
    console.error(`No benchmark expectation registered for ${benchmarkKey}`);
    process.exitCode = 2;
  } else {
    const detected = [...new Set(results.filter((result) => result.status === 'fail').map((result) => result.name))].sort();
    const wanted = [...expected.expected_failures].sort();
    const matches = JSON.stringify(detected) === JSON.stringify(wanted);
    console.log(`\n--- Benchmark result ---`);
    console.log(`expected_failures=${wanted.join(', ') || '(none)'}`);
    console.log(`detected_failures=${detected.join(', ') || '(none)'}`);
    console.log(matches ? 'benchmark=PASS' : 'benchmark=FAIL');
    process.exitCode = matches ? 0 : 1;
  }
}

if (report.summary.fail > 0) {
  if (!benchmarkMode) {
    process.exitCode = 1;
  }
}
