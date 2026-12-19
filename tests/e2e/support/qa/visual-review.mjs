import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

function identify(filePath) {
  try {
    const output = execFileSync('magick', ['identify', '-format', '%w|%h', filePath], {
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    }).trim();
    const [width, height] = output.split('|').map(Number);
    return { width, height };
  } catch {
    return { width: null, height: null };
  }
}

function sha256(filePath) {
  return createHash('sha256').update(fs.readFileSync(filePath)).digest('hex');
}

const screenshotsArg = process.argv[2];
const requirementsArg = process.argv[3];

const screenshotsDir = screenshotsArg
  ? path.resolve(projectRoot, screenshotsArg)
  : path.join(projectRoot, 'docs/ai-gbp-manager/evidence/r2/2026-12-20-connected-v2/screenshots');

const requirementsPath = requirementsArg
  ? path.resolve(projectRoot, requirementsArg)
  : path.join(projectRoot, 'tests/e2e/support/qa/review-requirements.json');

const requirements = fs.existsSync(requirementsPath)
  ? JSON.parse(fs.readFileSync(requirementsPath, 'utf8'))
  : {};

const images = fs.existsSync(screenshotsDir)
  ? fs.readdirSync(screenshotsDir).filter((name) => /\.(png|jpe?g|webp)$/i.test(name)).sort()
  : [];

const entries = images.map((filename) => {
  const filePath = path.join(screenshotsDir, filename);
  const dims = identify(filePath);
  const requirement = requirements[filename] || {};
  return {
    requirement_id: requirement.requirement_id || null,
    screenshot_filename: filename,
    viewport: dims.width && dims.height ? `${dims.width}x${dims.height}` : 'unknown',
    sha256: sha256(filePath),
    expected_result: requirement.expected_result || null,
    observed_result: null,
    exact_visible_evidence: null,
    severity: null,
    recommended_correction: null,
    confidence: null,
    verdict: 'pending',
  };
});

const report = {
  generatedAt: new Date().toISOString(),
  screenshotsDir,
  rubric: {
    functional_correctness: 25,
    business_intelligence_accuracy: 20,
    recommendation_consistency: 15,
    owner_usability: 15,
    visual_hierarchy: 10,
    mobile_experience: 10,
    accessibility: 5,
    total: 100,
    critical_failures_override: true,
  },
  entries,
};

const outDir = path.join(screenshotsDir, '..', 'qa-visual-review');
fs.mkdirSync(outDir, { recursive: true });
fs.writeFileSync(path.join(outDir, 'visual-review.json'), `${JSON.stringify(report, null, 2)}\n`);

console.log(JSON.stringify(report, null, 2));
console.log(`\n${images.length} screenshot(s) indexed. Review template written to ${path.relative(projectRoot, path.join(outDir, 'visual-review.json'))}`);
