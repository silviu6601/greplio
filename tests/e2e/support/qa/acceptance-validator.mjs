export const GENERIC_EVIDENCE = /see (readme|manifest|walkthrough|phpunit log)|see release-checkpoints|evidence\/growth-05-1-1\//i;

export function isSpecificEvidence(text) {
  return typeof text === "string" && text.trim() !== "" && !GENERIC_EVIDENCE.test(text);
}

export function isFabricatedPass(row, expectedRevision) {
  return row.Status === "PASS"
    && (!isSpecificEvidence(row.Evidence)
      || (expectedRevision !== undefined && row["Tested revision"] !== expectedRevision));
}

/**
 * @param {Array<Record<string, unknown>>} rows
 * @param {string[]} requiredIds
 * @param {string[]} knownIds
 * @param {string|undefined} expectedRevision
 * @returns {string[]} human-readable validation errors
 */
export function validateRows(rows, requiredIds, knownIds = requiredIds, expectedRevision = undefined) {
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

  return [...new Set(errors)];
}
