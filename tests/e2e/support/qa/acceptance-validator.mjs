import fs from "node:fs";
import path from "node:path";

export const GENERIC_EVIDENCE = /see (readme|manifest|walkthrough|phpunit log)|see release-checkpoints|evidence\/growth-05-1-1\//i;

export function isSpecificEvidence(text) {
  return typeof text === "string" && text.trim() !== "" && !GENERIC_EVIDENCE.test(text);
}

export function isFabricatedPass(row, expectedRevision) {
  return row.Status === "PASS"
    && (!isSpecificEvidence(row.Evidence)
      || (expectedRevision !== undefined && row["Tested revision"] !== expectedRevision));
}

const TEXT_EXTENSIONS = new Set([".json", ".txt", ".log", ".md", ".xml", ".html"]);

function artifactPath(reference, evidenceRoot) {
  if (typeof reference !== "string" || reference.trim() === "") {
    return null;
  }
  const candidate = path.resolve(evidenceRoot, reference.trim());
  const root = path.resolve(evidenceRoot);

  return candidate === root || !candidate.startsWith(root + path.sep) ? null : candidate;
}

function containsExecutionRecord(file, row) {
  const extension = path.extname(file).toLowerCase();
  if (!TEXT_EXTENSIONS.has(extension)) {
    return fs.statSync(file).size > 0;
  }
  const content = fs.readFileSync(file, "utf8");
  const markers = [row["Test ID"], row["Requirement ID"]].filter((value) => typeof value === "string" && value.trim() !== "");

  return markers.some((marker) => content.includes(marker));
}

/**
 * Evidence must be a real artifact inside the evidence directory, and a text
 * artifact must contain the requirement or test identifier it is claimed to
 * record. A valid-looking filename alone is not evidence.
 */
export function validateEvidenceArtifacts(rows, evidenceRoot) {
  const errors = [];

  for (const row of rows) {
    if (row.Status !== "PASS") {
      continue;
    }
    const file = artifactPath(row.Evidence, evidenceRoot);
    if (file === null) {
      errors.push(`${row["Requirement ID"]}: evidence path is empty or escapes the evidence directory`);

      continue;
    }
    if (!fs.existsSync(file)) {
      errors.push(`${row["Requirement ID"]}: evidence artifact not found: ${row.Evidence}`);

      continue;
    }
    if (!containsExecutionRecord(file, row)) {
      errors.push(`${row["Requirement ID"]}: evidence artifact does not contain the execution record: ${row.Evidence}`);
    }
  }

  return [...new Set(errors)];
}

/**
 * @param {Array<Record<string, unknown>>} rows
 * @param {string[]} requiredIds
 * @param {string[]} knownIds
 * @param {string|undefined} expectedRevision
 * @returns {string[]} human-readable validation errors
 */
export function validateRows(rows, requiredIds, knownIds = requiredIds, expectedRevision = undefined, options = {}) {
  const errors = [];
  const rowIds = rows.map((row) => row["Requirement ID"]);
  const duplicates = rowIds.filter((id, index, all) => all.indexOf(id) !== index);
  if (duplicates.length > 0) {
    errors.push(`Duplicate rows: ${[...new Set(duplicates)].join(", ")}`);
  }
  for (const id of requiredIds) {
    if (!rowIds.includes(id)) {
      errors.push(`Missing row: ${id}`);
    }
  }
  for (const id of rowIds) {
    if (!knownIds.includes(id)) {
      errors.push(`Unknown id: ${id}`);
    }
  }
  for (const row of rows) {
    if (row.Status === "PASS" && !isSpecificEvidence(row.Evidence)) {
      errors.push(`${row["Requirement ID"]}: PASS requires specific executed evidence`);
    }
    if (row.Status === "PASS" && isFabricatedPass(row, expectedRevision)) {
      errors.push(`${row["Requirement ID"]}: fabricated/default PASS or mismatched revision`);
    }
  }
  if (options.evidenceRoot) {
    errors.push(...validateEvidenceArtifacts(rows, options.evidenceRoot));
  }

  return [...new Set(errors)];
}
