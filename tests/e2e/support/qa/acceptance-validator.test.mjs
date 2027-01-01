import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { isFabricatedPass, isSpecificEvidence, validateEvidenceArtifacts, validateRows } from "./acceptance-validator.mjs";

const ids = ["1.1.1", "1.1.2", "1.1.3"];
const row = (id, status = "PASS", evidence = "specific-test-result.log", revision = "rev-1") => ({
  "Requirement ID": id,
  Status: status,
  Evidence: evidence,
  "Tested revision": revision,
});

test("missing requirement ids are detected", () => {
  const errors = validateRows([row("1.1.1")], ids);
  assert.ok(errors.some((error) => error.includes("Missing row: 1.1.2")));
});

test("duplicate ids are detected", () => {
  const errors = validateRows([row("1.1.1"), row("1.1.1"), row("1.1.2"), row("1.1.3")], ids);
  assert.ok(errors.some((error) => error.includes("Duplicate rows: 1.1.1")));
});

test("unknown ids are detected", () => {
  const errors = validateRows([row("9.9.9"), ...ids.map((id) => row(id))], ids);
  assert.ok(errors.some((error) => error.includes("Unknown id: 9.9.9")));
});

test("pass without specific evidence is rejected", () => {
  assert.equal(isSpecificEvidence("see README, manifest.json, walkthrough.json, phpunit log"), false);
  assert.equal(isSpecificEvidence("SearchInterpretationTest::test_named_treatments"), true);
  const errors = validateRows([row("1.1.1", "PASS", "see README"), row("1.1.2"), row("1.1.3")], ids);
  assert.ok(errors.some((error) => error.includes("1.1.1: PASS requires specific executed evidence")));
});

test("fabricated default pass and mismatched revision are rejected", () => {
  assert.equal(isFabricatedPass(row("1.1.1", "PASS", "see README"), "rev-1"), true);
  assert.equal(isFabricatedPass(row("1.1.1", "PASS", "test.log", "rev-2"), "rev-1"), true);
  assert.equal(isFabricatedPass(row("1.1.1", "PASS", "test.log", "rev-1"), "rev-1"), false);
});

test("NOT RUN without evidence is valid", () => {
  const errors = validateRows([row("1.1.1", "NOT RUN", ""), row("1.1.2", "NOT RUN", ""), row("1.1.3", "NOT RUN", "")], ids);
  assert.deepEqual(errors, []);
});

test("a fabricated evidence filename is rejected", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    const rows = [row("1.1.1", "PASS", "specific-test-result.log", "rev-1")];
    const errors = validateRows(rows, ids, ids, "rev-1", { evidenceRoot: dir });
    assert.ok(errors.some((error) => error.includes("evidence artifact not found")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("an empty execution artifact is rejected", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "empty.log"), "");
    const rows = [row("1.1.1", "PASS", "empty.log", "rev-1")];
    const errors = validateRows(rows, ids, ids, "rev-1", { evidenceRoot: dir });
    assert.ok(errors.some((error) => error.includes("does not contain the execution record")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("an execution artifact must name the requirement or test id", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "unrelated.log"), "Some other test passed.\n");
    const rows = [row("1.1.1", "PASS", "unrelated.log", "rev-1")];
    const errors = validateRows(rows, ids, ids, "rev-1", { evidenceRoot: dir });
    assert.ok(errors.some((error) => error.includes("does not contain the execution record")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("a mismatched tested revision is rejected", () => {
  const errors = validateRows([row("1.1.1", "PASS", "specific-test-result.log", "rev-2")], ids, ids, "rev-1");
  assert.ok(errors.some((error) => error.includes("mismatched revision")));
});

test("a fabricated pass with a specific-looking evidence name is still rejected", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "phpunit.xml"), "<testsuites></testsuites>");
    const errors = validateRows([row("1.1.1", "PASS", "phpunit.xml", "rev-1")], ids, ids, "rev-1", { evidenceRoot: dir });
    assert.ok(errors.some((error) => error.includes("does not contain the execution record")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("negative acceptance evidence cases are rejected", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    const invented = [row("1.1.1", "PASS", "invented.log", "rev-1")];
    assert.ok(validateRows(invented, ids, ids, "rev-1", { evidenceRoot: dir })
      .some((error) => error.includes("evidence artifact not found")));

    fs.writeFileSync(path.join(dir, "empty.log"), "");
    const empty = [row("1.1.1", "PASS", "empty.log", "rev-1")];
    assert.ok(validateRows(empty, ids, ids, "rev-1", { evidenceRoot: dir })
      .some((error) => error.includes("does not contain the execution record")));

    fs.writeFileSync(path.join(dir, "unrelated.log"), "Another test passed.\n");
    const unrelated = [row("1.1.1", "PASS", "unrelated.log", "rev-1")];
    assert.ok(validateRows(unrelated, ids, ids, "rev-1", { evidenceRoot: dir })
      .some((error) => error.includes("does not contain the execution record")));

    assert.ok(validateRows([row("1.1.1", "PASS", "unrelated.log", "rev-2")], ids, ids, "rev-1")
      .some((error) => error.includes("mismatched revision")));
    assert.ok(validateRows([row("1.1.1", "PASS", "unrelated.log", "rev-1")], ids, ids, "rev-1", { evidenceRoot: dir })
      .some((error) => error.includes("does not contain the execution record")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
