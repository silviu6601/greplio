import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { isFabricatedPass, isSpecificEvidence, parseExecutionArtifact, validateEvidenceArtifacts, validateRows } from "./acceptance-validator.mjs";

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
    assert.ok(errors.some((error) => error.includes("does not contain an executed result")));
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

test("a file containing only a requirement id is not an execution result", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "results.json"), JSON.stringify({ revision: "rev-1", results: [{ testId: "1.1.1" }] }));
    const errors = validateRows([row("1.1.1", "PASS", "results.json", "rev-1")], ids, ids, "rev-1", { evidenceRoot: dir });
    assert.ok(errors.some((error) => error.includes("records a non-passing result")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("a failed test from an older revision cannot validate a current pass", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "results.json"), JSON.stringify({
      revision: "rev-0",
      results: [{ testId: "1.1.1", status: "fail" }],
    }));
    const errors = validateRows([row("1.1.1", "PASS", "results.json", "rev-1")], ids, ids, "rev-1", { evidenceRoot: dir });
    assert.ok(errors.some((error) => error.includes("records a non-passing result")));
    assert.ok(errors.some((error) => error.includes("artifact revision rev-0 does not match rev-1")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("a structured execution artifact with a matching pass and revision is accepted", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "results.json"), JSON.stringify({
      revision: "rev-1",
      results: [{ testId: "1.1.1", status: "pass" }],
    }));
    const errors = validateRows([row("1.1.1", "PASS", "results.json", "rev-1")], ["1.1.1"], ["1.1.1"], "rev-1", { evidenceRoot: dir });
    assert.deepEqual(errors, []);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("phpunit junit parses status and revision", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    const file = path.join(dir, "phpunit-junit.xml");
    fs.writeFileSync(file, '<testsuites><testsuite name="x" tests="2"><properties><property name="revision" value="rev-9"/></properties>'
      + '<testcase name="ok_test" classname="X" file="x.php"/><testcase name="bad_test" classname="X" file="x.php"><failure>no</failure></testcase></testsuite></testsuites>');
    const artifact = parseExecutionArtifact(file);
    assert.equal(artifact.kind, "phpunit");
    assert.equal(artifact.revision, "rev-9");
    assert.deepEqual(artifact.results, [
      { id: "ok_test", status: "pass" },
      { id: "bad_test", status: "fail" },
    ]);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test("unsupported structured artifacts and missing artifact revisions are rejected", () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "acceptance-evidence-"));
  try {
    fs.writeFileSync(path.join(dir, "unsupported.json"), JSON.stringify({
      revision: "rev-1",
      unsupported: [{ testId: "1.1.1", status: "pass" }],
    }));
    const unsupported = validateRows(
      [row("1.1.1", "PASS", "unsupported.json", "rev-1")],
      ["1.1.1"],
      ["1.1.1"],
      "rev-1",
      { evidenceRoot: dir },
    );
    assert.ok(unsupported.some((error) => error.includes("unsupported structured evidence type")));

    fs.writeFileSync(path.join(dir, "missing-revision.json"), JSON.stringify({
      results: [{ testId: "1.1.1", status: "pass" }],
    }));
    const missingRevision = validateRows(
      [row("1.1.1", "PASS", "missing-revision.json", "rev-1")],
      ["1.1.1"],
      ["1.1.1"],
      "rev-1",
      { evidenceRoot: dir },
    );
    assert.ok(missingRevision.some((error) => error.includes("missing its tested revision")));

    assert.ok(validateRows(
      [row("1.1.1", "PASS", "missing-revision.json", "")],
      ["1.1.1"],
      ["1.1.1"],
      "rev-1",
    ).some((error) => error.includes("mismatched revision")));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
