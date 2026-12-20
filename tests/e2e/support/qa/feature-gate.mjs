import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

const VAGUE_PATTERNS = [
  /\bworks correctly\b/i,
  /\bfeature completed\b/i,
  /\bimplementation complete\b/i,
  /\btests pass\b/i,
  /\bai intelligence implemented\b/i,
];

function fail(code, message) {
  return { code, message };
}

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

function sha256(file) {
  return createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function git(args) {
  const result = spawnSync('git', args, { cwd: projectRoot, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
  return { ok: result.status === 0, output: result.stdout?.trim() || '', error: result.stderr?.trim() || '' };
}

function runPhpTests(filter) {
  const result = spawnSync(
    'php',
    ['artisan', 'test', '--compact', `--filter=${filter}`],
    { cwd: projectRoot, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] },
  );
  return {
    ok: result.status === 0,
    output: `${result.stdout || ''}\n${result.stderr || ''}`,
    raw: result.stdout || '',
  };
}

function parsePhpTestSummary(output) {
  const match = output.match(/Tests:\s*(\d+)\s+passed(?:,\s*(\d+)\s+failed)?/i);
  if (!match) {
    return { ran: null, passed: null, failed: null };
  }
  return { ran: Number(match[1]) + (match[2] ? Number(match[2]) : 0), passed: Number(match[1]), failed: match[2] ? Number(match[2]) : 0 };
}

function isConcrete(criterion) {
  if (typeof criterion !== 'string' || criterion.trim().length < 20) {
    return false;
  }
  const lower = criterion.toLowerCase();
  if (VAGUE_PATTERNS.some((pattern) => pattern.test(lower))) {
    return false;
  }
  return /given\b.+\bwhen\b.+\bthen\b/is.test(criterion) || /\bwhen\b.+\bthen\b/is.test(criterion);
}

function globMatch(evidenceDir, pattern) {
  const normalized = pattern.replace(/\\/g, '/');
  const prefix = normalized.split('*')[0].replace(/\/$/, '');
  const files = walk(evidenceDir).map((file) => path.relative(evidenceDir, file).replace(/\\/g, '/'));
  if (!normalized.includes('*')) {
    return files.includes(normalized);
  }
  const regex = new RegExp(`^${normalized.split('*').map((s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('.*')}$`, 'i');
  return files.some((file) => regex.test(file));
}

function imageFiles(evidenceDir) {
  return walk(evidenceDir).filter((file) => /\.(png|jpe?g|webp)$/i.test(file));
}

export function runGate({ contract, testedSha, evidenceDir, runTests = true }) {
  const failures = [];
  const checks = [];
  const push = (name, ok, detail) => {
    checks.push({ name, status: ok ? 'pass' : 'fail', detail });
    if (!ok) {
      failures.push(detail);
    }
  };

  let registry;
  try {
    registry = JSON.parse(fs.readFileSync(path.join(projectRoot, 'docs/ai-gbp-manager/feature-inventory/feature-registry.json'), 'utf8'));
  } catch (error) {
    push('registry_load', false, fail('registry_load', `Feature registry unreadable: ${error.message}`));
    return { passed: false, failures, checks };
  }

  const registryIds = new Set(registry.features.map((f) => f.id));
  const mandatoryDenominator = new Set(registry.frozen_denominator.mandatory_feature_ids);

  if (!contract || typeof contract !== 'object') {
    push('contract_load', false, fail('contract_load', 'Batch contract is missing or not an object.'));
    return { passed: false, failures, checks };
  }

  if (!contract.tested_revision || testedSha !== contract.tested_revision) {
    push('revision_match', false, fail('revision_mismatch', `Tested build mismatch: gate=${testedSha || 'none'} contract=${contract.tested_revision || 'none'}.`));
  } else {
    const valid = git(['rev-parse', '--verify', `${testedSha}^{commit}`]);
    if (!valid.ok) {
      push('revision_match', false, fail('revision_mismatch', `Tested revision is not a commit in this repository: ${testedSha}`));
    } else {
      push('revision_match', true, `Tested revision ${testedSha.slice(0, 7)} is a known commit.`);
    }
  }

  const batchIds = Array.isArray(contract.mandatory_feature_ids) ? contract.mandatory_feature_ids : [];
  const previouslyApproved = Array.isArray(contract.previously_approved_scope) ? contract.previously_approved_scope : batchIds;

  for (const id of batchIds) {
    if (!registryIds.has(id)) {
      push(`missing_mandatory:${id}`, false, fail('missing_mandatory_feature', `Mandatory feature ID not present in registry: ${id}`));
    }
  }
  for (const id of batchIds) {
    if (!mandatoryDenominator.has(id)) {
      push(`scope_unknown:${id}`, false, fail('scope_not_in_frozen_denominator', `Feature ${id} is not part of the frozen mandatory denominator.`));
    }
  }
  for (const id of previouslyApproved) {
    if (!batchIds.includes(id)) {
      push(`scope_reduced:${id}`, false, fail('scope_reduced', `Previously approved feature silently removed from the batch: ${id}`));
    }
  }

  const contractFeatures = Array.isArray(contract.features) ? contract.features : [];
  const contractFeatureIds = new Set(contractFeatures.map((f) => f.feature_id));
  for (const id of batchIds) {
    if (!contractFeatureIds.has(id)) {
      push(`contract_missing:${id}`, false, fail('contract_entry_missing', `No contract entry for mandatory feature: ${id}`));
    }
  }

  if (contract.acceptance && contract.acceptance.independently_accepted !== false) {
    push('self_acceptance', false, fail('self_acceptance', 'Contract marks independent acceptance as granted; a passing gate is reviewable, not accepted.'));
  } else {
    push('self_acceptance', true, 'Independent acceptance not self-awarded.');
  }

  for (const feature of contractFeatures) {
    const id = feature.feature_id;
    const mandatory = batchIds.includes(id);

    if (!Array.isArray(feature.acceptance_criteria) || feature.acceptance_criteria.length === 0) {
      push(`criteria:${id}`, !mandatory, mandatory ? fail('missing_acceptance_criteria', `No acceptance criteria for ${id}.`) : { code: 'warn' });
    } else if (mandatory && !feature.acceptance_criteria.some(isConcrete)) {
      push(`criteria:${id}`, false, fail('vague_acceptance_criteria', `Acceptance criteria for ${id} are not concrete Given/When/Then outcomes.`));
    } else {
      push(`criteria:${id}`, true, `Concrete acceptance criteria present for ${id}.`);
    }

    const mappings = feature.test_mappings || {};
    const phpTests = Array.isArray(mappings.php) ? mappings.php : [];
    const nodeTests = Array.isArray(mappings.node) ? mappings.node : [];
    const hasMappings = phpTests.length > 0 || nodeTests.length > 0;
    if (!hasMappings) {
      push(`test_mapping:${id}`, !mandatory, mandatory ? fail('missing_test_mapping', `No executable test mapping for ${id}.`) : { code: 'warn' });
    }

    const scenarios = Array.isArray(feature.acceptance_scenarios) ? feature.acceptance_scenarios : [];
    if (mandatory && runTests) {
      for (const scenario of scenarios) {
        const result = spawnSync(scenario, { cwd: projectRoot, shell: true, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
        push(`scenario:${id}:${scenario}`, result.status === 0, result.status === 0
          ? { code: 'ok' }
          : fail('acceptance_scenario_failed', `Acceptance scenario failed for ${id}: ${scenario}`));
      }
    }

    if (mandatory && runTests) {
      for (const filter of phpTests) {
        const result = runPhpTests(filter);
        const summary = parsePhpTestSummary(result.output);
        if (!result.ok) {
          push(`php_tests:${id}:${filter}`, false, fail('mandatory_tests_failed', `PHP tests failed for ${id} (${filter}): ${result.output.split('\n').filter((l) => /FAIL|Error|Failed/i.test(l)).slice(0, 4).join(' | ')}`));
        } else if (summary.ran === null || summary.ran === 0) {
          push(`php_tests:${id}:${filter}`, false, fail('mandatory_tests_skipped', `PHP tests did not execute for ${id} (${filter}).`));
        } else {
          push(`php_tests:${id}:${filter}`, true, `${summary.passed} passed / ${summary.ran} total for ${filter}.`);
        }
      }
      for (const file of nodeTests) {
        const result = spawnSync('node', ['--test', file], { cwd: projectRoot, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
        if (result.status !== 0) {
          push(`node_tests:${id}:${file}`, false, fail('mandatory_tests_failed', `Node tests failed for ${id} (${file}).`));
        } else {
          push(`node_tests:${id}:${file}`, true, `Node tests passed for ${file}.`);
        }
      }
    }

    if (!feature.customer_outcome || typeof feature.customer_outcome !== 'string' || feature.customer_outcome.length < 10) {
      push(`outcome:${id}`, !mandatory, mandatory ? fail('missing_customer_outcome', `No customer outcome described for ${id}.`) : { code: 'warn' });
    }

    const browserBlocked = feature.browser_externally_blocked === true;
    const browserScenarios = Array.isArray(feature.browser_scenarios) ? feature.browser_scenarios : [];
    if (mandatory && !browserBlocked && browserScenarios.length === 0) {
      push(`browser:${id}`, false, fail('missing_browser_scenarios', `No browser scenarios for ${id}.`));
    }
    if (mandatory && browserBlocked) {
      push(`browser:${id}`, true, `${id} browser verification classified as externally blocked.`);
    }

    const artifacts = Array.isArray(feature.required_artifacts) ? feature.required_artifacts : [];
    for (const artifact of artifacts) {
      const exists = globMatch(evidenceDir, artifact);
      push(`artifact:${id}:${artifact}`, exists, exists ? { code: 'ok' } : fail('missing_artifact', `Required artifact missing for ${id}: ${artifact}`));
    }

    const claimsImplemented = feature.implementation_status === 'implemented';
    const hasEvidence = artifacts.length > 0 || browserScenarios.length > 0 || browserBlocked || feature.real_data_evidence;
    if (mandatory && claimsImplemented && !hasEvidence) {
      push(`claims:${id}`, false, fail('claims_exceed_evidence', `${id} claims implemented but provides no evidence or blocker.`));
    }
  }

  const checksumFile = path.join(evidenceDir, 'checksums.sha256');
  if (fs.existsSync(checksumFile)) {
    const lines = fs.readFileSync(checksumFile, 'utf8').split(/\r?\n/).filter((line) => line.trim());
    let mismatch = 0;
    for (const line of lines) {
      const [expected, relative] = line.trim().split(/\s+/, 2);
      if (!expected || !relative) {
        mismatch += 1;
        continue;
      }
      const file = path.join(evidenceDir, relative);
      if (!fs.existsSync(file)) {
        mismatch += 1;
        continue;
      }
      if (sha256(file) !== expected) {
        mismatch += 1;
      }
    }
    push('checksums', mismatch === 0, mismatch === 0 ? { code: 'ok' } : fail('checksum_mismatch', `${mismatch} checksum entries failed or referenced missing files.`));
  } else if (contract.require_checksums === true) {
    push('checksums', false, fail('missing_checksums', 'Contract requires checksums.sha256 but the evidence folder has none.'));
  } else {
    push('checksums', true, 'No checksum file required.');
  }

  const images = imageFiles(evidenceDir);
  const reused = new Set();
  for (const pair of contract.reused_screenshots || []) {
    reused.add(`${pair[0]}::${pair[1]}`);
    reused.add(`${pair[1]}::${pair[0]}`);
  }
  const byHash = new Map();
  let duplicates = 0;
  for (const file of images) {
    const digest = sha256(file);
    const relative = path.relative(evidenceDir, file);
    for (const prior of byHash.get(digest) || []) {
      if (!reused.has(`${prior}::${relative}`)) {
        duplicates += 1;
      }
    }
    byHash.set(digest, [...(byHash.get(digest) || []), relative]);
  }
  push('duplicate_screenshots', duplicates === 0, duplicates === 0 ? { code: 'ok' } : fail('duplicate_screenshots', `${duplicates} identical screenshot pair(s) represent distinct states without a declared reuse.`));

  const passed = failures.length === 0;
  return { passed, failures, checks };
}

function parseArgs(argv) {
  const args = { contract: null, sha: null, evidence: null };
  for (let i = 0; i < argv.length; i += 1) {
    if (argv[i] === '--contract') args.contract = argv[++i];
    else if (argv[i] === '--sha') args.sha = argv[++i];
    else if (argv[i] === '--evidence') args.evidence = argv[++i];
  }
  return args;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const args = parseArgs(process.argv.slice(2));
  if (!args.contract || !args.sha || !args.evidence) {
    console.error('Usage: node feature-gate.mjs --contract <contract.json> --sha <sha> --evidence <dir>');
    process.exit(2);
  }
  const contract = JSON.parse(fs.readFileSync(path.resolve(projectRoot, args.contract), 'utf8'));
  const evidenceDir = path.resolve(projectRoot, args.evidence);
  if (!fs.existsSync(evidenceDir)) {
    console.error(`Evidence directory not found: ${args.evidence}`);
    process.exit(2);
  }
  const result = runGate({ contract, testedSha: args.sha, evidenceDir });
  console.log(JSON.stringify(result, null, 2));
  process.exit(result.passed ? 0 : 1);
}
