import test from "node:test";
import assert from "node:assert/strict";
import { isFabricatedPass, isSpecificEvidence, validateRows } from "./acceptance-validator.mjs";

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
