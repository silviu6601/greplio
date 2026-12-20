import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { runGate } from './feature-gate.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

const PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
  'base64',
);

function headSha() {
  return execFileSync('git', ['rev-parse', 'HEAD'], { cwd: projectRoot, encoding: 'utf8' }).trim();
}

function makeDir(name) {
  return fs.mkdtempSync(path.join(os.tmpdir(), `${name}-`));
}

function baseContract(overrides = {}) {
  return {
    contract_version: 1,
    batch_id: 'self-test',
    tested_revision: headSha(),
    mandatory_feature_ids: ['G4-08'],
    previously_approved_scope: ['G4-08'],
    reused_screenshots: [],
    features: [
      {
        feature_id: 'G4-08',
        mandatory: true,
        acceptance_criteria: ['Given a connected location, when Profile Guard scans it, then it renders a risk summary and persists a scan.'],
        test_mappings: { php: [] },
        required_artifacts: [],
        browser_scenarios: ['guard-summary'],
        customer_outcome: 'Owner sees the most valuable next action.',
      },
    ],
    acceptance: { independently_accepted: false },
    ...overrides,
  };
}

function expectFailure(name, contract, evidenceDir, options = {}) {
  const result = runGate({ contract, testedSha: contract.tested_revision, evidenceDir, runTests: options.runTests ?? false });
  assert.equal(result.passed, false, `${name} should be rejected`);
  assert.ok(result.failures.length > 0, `${name} should list failures`);
  return result;
}

test('gate rejects a missing mandatory feature ID', () => {
  const contract = baseContract({ mandatory_feature_ids: ['XX-NOPE'], previously_approved_scope: ['XX-NOPE'], features: [] });
  const result = expectFailure('missing mandatory', contract, makeDir('gate'));
  assert.ok(result.failures.some((f) => f.code === 'missing_mandatory_feature'));
});

test('gate rejects missing browser evidence', () => {
  const contract = baseContract();
  contract.features[0].browser_scenarios = [];
  contract.features[0].browser_externally_blocked = false;
  const result = expectFailure('missing browser', contract, makeDir('gate'));
  assert.ok(result.failures.some((f) => f.code === 'missing_browser_scenarios'));
});

test('gate rejects a failed acceptance scenario', () => {
  const contract = baseContract();
  contract.features[0].acceptance_scenarios = ['node -e "process.exit(1)"'];
  const result = expectFailure('failed scenario', contract, makeDir('gate'), { runTests: true });
  assert.ok(result.failures.some((f) => f.code === 'acceptance_scenario_failed'));
});

test('gate rejects a missing report HTML or PDF', () => {
  const contract = baseContract();
  contract.features[0].required_artifacts = ['report.html', 'report.pdf'];
  const result = expectFailure('missing report', contract, makeDir('gate'));
  assert.ok(result.failures.some((f) => f.code === 'missing_artifact'));
});

test('gate rejects an empty screenshots directory', () => {
  const evidenceDir = makeDir('gate');
  fs.mkdirSync(path.join(evidenceDir, 'screenshots'));
  const contract = baseContract();
  contract.features[0].required_artifacts = ['screenshots/*.png'];
  const result = expectFailure('empty screenshots', contract, evidenceDir);
  assert.ok(result.failures.some((f) => f.code === 'missing_artifact'));
});

test('gate rejects duplicate screenshots representing distinct states', () => {
  const evidenceDir = makeDir('gate');
  fs.mkdirSync(path.join(evidenceDir, 'screenshots'));
  fs.writeFileSync(path.join(evidenceDir, 'screenshots', 'before.png'), PNG);
  fs.writeFileSync(path.join(evidenceDir, 'screenshots', 'after.png'), PNG);
  const result = expectFailure('duplicate screenshots', baseContract(), evidenceDir);
  assert.ok(result.failures.some((f) => f.code === 'duplicate_screenshots'));
});

test('gate rejects an invalid evidence checksum', () => {
  const evidenceDir = makeDir('gate');
  fs.writeFileSync(path.join(evidenceDir, 'report.html'), '<html>ok</html>');
  fs.writeFileSync(path.join(evidenceDir, 'checksums.sha256'), `${'0'.repeat(64)}  report.html\n`);
  const contract = baseContract({ require_checksums: true });
  const result = expectFailure('bad checksum', contract, evidenceDir);
  assert.ok(result.failures.some((f) => f.code === 'checksum_mismatch'));
});

test('gate rejects a stale implementation revision', () => {
  const contract = baseContract();
  contract.tested_revision = 'deadbeef'.repeat(5);
  const result = expectFailure('stale revision', contract, makeDir('gate'));
  assert.ok(result.failures.some((f) => f.code === 'revision_mismatch'));
});

test('gate rejects an incorrect completion claim', () => {
  const contract = baseContract();
  contract.features[0].implementation_status = 'implemented';
  contract.features[0].required_artifacts = [];
  contract.features[0].browser_scenarios = [];
  contract.features[0].browser_externally_blocked = false;
  contract.features[0].real_data_evidence = null;
  const result = expectFailure('claims exceed evidence', contract, makeDir('gate'));
  assert.ok(result.failures.some((f) => f.code === 'claims_exceed_evidence'));
});

test('gate rejects unauthorized self-acceptance', () => {
  const contract = baseContract({ acceptance: { independently_accepted: true } });
  const result = expectFailure('self acceptance', contract, makeDir('gate'));
  assert.ok(result.failures.some((f) => f.code === 'self_acceptance'));
});

test('healthy control passes the gate', () => {
  const skipPhp = process.env.FEATURE_GATE_SKIP_PHP === '1';
  const evidenceDir = makeDir('gate-healthy');
  fs.mkdirSync(path.join(evidenceDir, 'screenshots'));
  fs.writeFileSync(path.join(evidenceDir, 'screenshots', 'guard.png'), PNG);
  fs.writeFileSync(path.join(evidenceDir, 'report.html'), '<html>guard summary</html>');
  const digest = createHash('sha256').update(PNG).digest('hex');
  fs.writeFileSync(path.join(evidenceDir, 'checksums.sha256'), `${digest}  screenshots/guard.png\n`);

  const contract = baseContract({
    require_checksums: true,
    features: [
      {
        feature_id: 'G4-08',
        mandatory: true,
        acceptance_criteria: ['Given a connected location, when Profile Guard scans it, then it renders a risk summary and persists a scan.'],
        test_mappings: { php: ['DashboardAssessmentReconciliationTest'] },
        acceptance_scenarios: ['node -e "process.exit(0)"'],
        required_artifacts: ['report.html', 'screenshots/guard.png'],
        browser_scenarios: ['guard-summary'],
        customer_outcome: 'Owner sees the most valuable next action.',
        implementation_status: 'implemented',
      },
    ],
  });

  const result = runGate({ contract, testedSha: headSha(), evidenceDir, runTests: !skipPhp });
  assert.equal(result.passed, true, JSON.stringify(result.failures));
});
