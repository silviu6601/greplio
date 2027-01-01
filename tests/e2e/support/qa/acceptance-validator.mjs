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
  const markers = [...testIds(row), row["Requirement ID"]].filter((value) => typeof value === "string" && value.trim() !== "");

  return markers.some((marker) => content.includes(marker));
}

function jsonContent(file) {
  try {
    const parsed = JSON.parse(fs.readFileSync(file, "utf8"));

    return typeof parsed === "object" && parsed !== null ? parsed : null;
  } catch {
    return null;
  }
}

/**
 * @param {string} file absolute path to an execution artifact
 * @returns {{revision: string|null, results: Array<{id: string, status: string}>, kind: string}}
 */
export function parseExecutionArtifact(file) {
  const extension = path.extname(file).toLowerCase();
  const content = fs.readFileSync(file, "utf8");

  if (extension === ".xml") {
    return parseJunit(content);
  }

  if (extension === ".json") {
    const json = jsonContent(file);
    if (json === null) {
      return { revision: null, results: [], kind: "unknown" };
    }

    if (Array.isArray(json.checks)) {
      return {
        revision: typeof json.revision === "string" ? json.revision : null,
        kind: "playwright",
        results: json.checks.map((check) => ({
          id: String(check.id ?? ""),
          status: String(check.status ?? ""),
        })),
      };
    }

    if (Array.isArray(json.tests)) {
      return {
        revision: typeof json.revision === "string" ? json.revision : null,
        kind: "node",
        results: json.tests.map((test) => ({
          id: String(test.name ?? ""),
          status: String(test.status ?? ""),
        })),
      };
    }

    if (Array.isArray(json.records)) {
      return {
        revision: typeof json.revision === "string" ? json.revision : null,
        kind: "manual",
        results: json.records.map((record) => ({
          id: String(record.id ?? ""),
          status: record.result === "pass" ? "pass" : String(record.result ?? ""),
        })),
      };
    }

    if (Array.isArray(json.results)) {
      return {
        revision: typeof json.revision === "string" ? json.revision : null,
        kind: "execution",
        results: json.results.map((result) => ({
          id: String(result.testId ?? result.id ?? ""),
          status: String(result.status ?? ""),
        })),
      };
    }
  }

  return { revision: null, results: [], kind: "unknown" };
}

/** @param {string} content JUnit XML */
function parseJunit(content) {
  const revision = content.match(/<property\s+name="revision"\s+value="([^"]+)"/)?.[1] ?? null;
  const results = [];

  for (const match of content.matchAll(/<testcase\b([^>]*?)(?:\/>|>(.*?)<\/testcase>)/gs)) {
    const attributes = match[1] ?? "";
    const name = attributes.match(/\bname="([^"]+)"/)?.[1] ?? "";
    const body = match[2] ?? "";
    const status = /<skipped\b/i.test(body) ? "skipped" : (/<failure\b|<error\b/i.test(body) ? "fail" : "pass");
    results.push({ id: name, status });
  }

  return { revision, kind: "phpunit", results };
}

function testIds(row) {
  const value = typeof row["Test ID"] === "string" && row["Test ID"].trim() !== ""
    ? row["Test ID"]
    : row["Requirement ID"];
  if (typeof value !== "string") {
    return [];
  }

  return [...new Set(value.split(/[,;|]+/).map((part) => part.trim()).filter(Boolean))];
}

/**
 * Evidence must be a real artifact inside the evidence directory, and a text
 * artifact must record a real executed outcome for the requirement or test it
 * is claimed to record. A filename or a bare identifier alone is not evidence.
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
    const artifact = parseExecutionArtifact(file);
    if (artifact.kind === "unknown") {
      if (path.extname(file).toLowerCase() === ".json") {
        errors.push(`${row["Requirement ID"]}: unsupported structured evidence type: ${row.Evidence}`);

        continue;
      }
      // Plain-text logs keep the original identifier-presence check.
      if (!containsExecutionRecord(file, row)) {
        errors.push(`${row["Requirement ID"]}: evidence artifact does not contain the execution record: ${row.Evidence}`);
      }

      continue;
    }
    if (artifact.revision === null && row["Tested revision"]) {
      errors.push(`${row["Requirement ID"]}: evidence artifact is missing its tested revision: ${row.Evidence}`);
    }
    for (const id of testIds(row)) {
      const result = artifact.results.find((entry) => entry.id === id);
      if (result === undefined) {
        errors.push(`${row["Requirement ID"]}: evidence artifact does not contain an executed result for ${id}: ${row.Evidence}`);

        continue;
      }
      if (result.status !== "pass") {
        errors.push(`${row["Requirement ID"]}: evidence artifact records a non-passing result (${result.status}) for ${id}`);
      }
      if (artifact.revision !== null && row["Tested revision"] && artifact.revision !== row["Tested revision"]) {
        errors.push(`${row["Requirement ID"]}: evidence artifact revision ${artifact.revision} does not match ${row["Tested revision"]}`);
      }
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
