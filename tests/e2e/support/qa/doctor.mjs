import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

function loadLocalEnv() {
  const envFile = path.join(projectRoot, '.env.playwright');
  if (!fs.existsSync(envFile)) {
    return;
  }
  for (const rawLine of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) {
      continue;
    }
    const equals = line.indexOf('=');
    if (equals === -1) {
      continue;
    }
    const key = line.slice(0, equals).trim();
    let value = line.slice(equals + 1).trim();
    if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) {
      value = value.slice(1, -1);
    }
    if (process.env[key] === undefined) {
      process.env[key] = value;
    }
  }
}

loadLocalEnv();

function run(cmd, args, options = {}) {
  try {
    return {
      ok: true,
      output: execFileSync(cmd, args, {
        encoding: 'utf8',
        stdio: ['ignore', 'pipe', 'pipe'],
        ...options,
      }).trim(),
    };
  } catch (error) {
    return {
      ok: false,
      output: error?.stdout?.trim?.() || '',
      error: error?.stderr?.trim?.() || String(error?.message || error),
    };
  }
}

function versionOf(bin, args = ['--version']) {
  const result = run(bin, args);
  if (!result.ok) {
    return null;
  }
  return result.output.split(/\r?\n/)[0];
}

function nodePackageVersion(packageName) {
  const packageJson = path.join(projectRoot, 'node_modules', packageName, 'package.json');
  if (!fs.existsSync(packageJson)) {
    return null;
  }
  try {
    return JSON.parse(fs.readFileSync(packageJson, 'utf8')).version ?? null;
  } catch {
    return null;
  }
}

async function appIsReachable(baseURL) {
  try {
    const response = await fetch(baseURL, { redirect: 'manual', signal: AbortSignal.timeout(8000) });
    return { ok: true, status: response.status };
  } catch (error) {
    return { ok: false, error: String(error?.cause?.code || error?.message || error) };
  }
}

function skills() {
  const skillsDir = path.join(projectRoot, '.agents', 'skills');
  if (!fs.existsSync(skillsDir)) {
    return [];
  }
  return fs
    .readdirSync(skillsDir, { withFileTypes: true })
    .filter((entry) => entry.isDirectory() && fs.existsSync(path.join(skillsDir, entry.name, 'SKILL.md')))
    .map((entry) => entry.name)
    .sort();
}

const baseURL = process.env.PLAYWRIGHT_BASE_URL || process.env.APP_URL || 'http://127.0.0.1:8000';

const binaries = ['node', 'npm', 'php', 'composer', 'codex', 'playwright-cli', 'ffmpeg', 'magick', 'pdftotext', 'jq', 'gh', 'tesseract', 'mailpit', 'python3'];
const binaryReport = {};
for (const bin of binaries) {
  const found = run('which', [bin]);
  binaryReport[bin] = found.ok ? found.output.trim() : null;
}

const report = {
  generatedAt: new Date().toISOString(),
  projectRoot,
  baseURL,
  app: await appIsReachable(baseURL),
  binaries: binaryReport,
  versions: {
    node: versionOf('node', ['-v']),
    npm: versionOf('npm', ['-v']),
    php: versionOf('php', ['-v'])?.split(/\s+/)[1] ?? null,
    composer: versionOf('composer')?.replace(/^Composer version\s+/i, '') ?? null,
    codex: versionOf('codex') ?? null,
    playwrightCli: versionOf('playwright-cli') ?? null,
    playwrightTest: nodePackageVersion('@playwright/test'),
    axePlaywright: nodePackageVersion('@axe-core/playwright'),
    ffmpeg: versionOf('ffmpeg')?.split(/\s+/)[2] ?? null,
    imageMagick: versionOf('magick', ['-version']) ?? null,
    poppler: versionOf('pdftotext', ['-v']) ?? null,
    jq: versionOf('jq') ?? null,
    gh: versionOf('gh') ?? null,
    tesseract: versionOf('tesseract') ?? null,
    mailpit: versionOf('mailpit', ['version']) ?? null,
  },
  laravel: {
    framework: run('php', ['artisan', '--version'], { cwd: projectRoot }).ok
      ? run('php', ['artisan', '--version'], { cwd: projectRoot }).output
      : null,
    appUrl: run('php', ['artisan', 'config:show', 'app.url'], { cwd: projectRoot }).ok
      ? run('php', ['artisan', 'config:show', 'app.url'], { cwd: projectRoot }).output.split(/\s{2,}/).at(-1)?.trim()
      : null,
    database: run('php', ['artisan', 'config:show', 'database.default'], { cwd: projectRoot }).ok
      ? run('php', ['artisan', 'config:show', 'database.default'], { cwd: projectRoot }).output.split(/\s{2,}/).at(-1)?.trim()
      : null,
  },
  skills: skills(),
  pythonImaging: {
    pillow: versionOf('python3', ['-c', 'import PIL; print(PIL.__version__)']),
    scikitImage: versionOf('python3', ['-c', 'import skimage; print(skimage.__version__)']),
  },
};

console.log(JSON.stringify(report, null, 2));

const missing = Object.entries(report.binaries).filter(([, value]) => !value).map(([key]) => key);
console.log('\n--- Doctor summary ---');
console.log(`app ${report.app.ok ? `reachable (HTTP ${report.app.status})` : `UNREACHABLE (${report.app.error})`}`);
console.log(`skills: ${report.skills.length} discovered`);
console.log(missing.length ? `missing binaries: ${missing.join(', ')}` : 'required binaries: all present');

const evidenceDir = path.join(projectRoot, 'docs/ai-gbp-manager/evidence/qa/2026-12-20-qa-infrastructure');
const outDir = path.join(evidenceDir, 'doctor');
fs.mkdirSync(outDir, { recursive: true });
fs.writeFileSync(path.join(outDir, 'qa-doctor.json'), `${JSON.stringify(report, null, 2)}\n`);
