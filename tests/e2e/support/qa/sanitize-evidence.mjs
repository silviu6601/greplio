import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const projectRoot = path.resolve(__dirname, '..', '..', '..', '..');

export const REDACTED = '[REDACTED]';

/**
 * Private identifiers that must never appear in public evidence. Values are
 * matched case-insensitively and replaced with a fixed marker so a reviewer can
 * still see that something was removed without reading the secret itself.
 */
const PRIVATE_IDENTIFIERS = [
  'tomtoe6600@gmail.com',
  'r2owner@greplio.test',
  'greplio.test',
];

const PRIVATE_IDENTIFIER_PATTERN = new RegExp(
  PRIVATE_IDENTIFIERS.map((value) => value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|'),
  'gi',
);

/**
 * Replace one HTML attribute's value while preserving the attribute name and
 * the rest of the document. This keeps the exported page readable even though
 * the interactive Livewire/CSRF state is no longer functional.
 */
function redactAttributeValue(html, attributeName) {
  const pattern = new RegExp(`(${attributeName}=)(["'])(.*?)(\\2)`, 'gis');
  return html.replace(pattern, (_match, prefix, quote, value) => {
    if (value === '' || value === REDACTED) {
      return `${prefix}${quote}${value}${quote}`;
    }
    return `${prefix}${quote}${REDACTED}${quote}`;
  });
}

/**
 * Remove serialized Livewire state and authentication tokens from exported
 * HTML. The rendered customer-facing DOM stays intact; only the hidden,
 * session-bound machinery is stripped.
 */
export function sanitizeHtml(html) {
  let sanitized = html;

  // CSRF token stored in the <meta> tag and in hidden form inputs.
  sanitized = sanitized.replace(
    /(<meta[^>]+name=["']csrf-token["'][^>]+content=)(["'])(.*?)(\2)/gis,
    (_match, prefix, quote) => `${prefix}${quote}${REDACTED}${quote}`,
  );
  sanitized = sanitized.replace(
    /(<input[^>]+name=["']_token["'][^>]+value=)(["'])(.*?)(\2)/gis,
    (_match, prefix, quote) => `${prefix}${quote}${REDACTED}${quote}`,
  );

  // Livewire component state. These attributes carry serialized component
  // snapshots and effects that can include tenant, location and auth-adjacent
  // data; the evidence export is read-only, so the values are not needed.
  sanitized = redactAttributeValue(sanitized, 'wire:snapshot');
  sanitized = redactAttributeValue(sanitized, 'wire:effects');

  // Any inline Livewire bootstrap configuration.
  sanitized = sanitized.replace(
    /(<script[^>]*>)([\s\S]*?window\.(?:livewire|Livewire)[\s\S]*?)(<\/script>)/gi,
    (_match, open, body, close) => `${open}\n/* ${REDACTED} Livewire bootstrap state */\n${close}`,
  );

  // Private account identifiers.
  sanitized = sanitized.replace(PRIVATE_IDENTIFIER_PATTERN, REDACTED);

  return sanitized;
}

/**
 * Redact private identifiers from a non-HTML text document (README, JSON,
 * logs). JSON files are left structurally valid; only known private strings
 * are replaced.
 */
export function sanitizeText(text) {
  return text.replace(PRIVATE_IDENTIFIER_PATTERN, REDACTED);
}

/**
 * Write a sanitized file, leaving the input file untouched.
 *
 * @returns {string} the destination path
 */
export function writeSanitized(sourcePath, destinationPath) {
  const raw = fs.readFileSync(sourcePath, 'utf8');
  const isHtml = /\.html?$/i.test(sourcePath);
  const sanitized = isHtml ? sanitizeHtml(raw) : sanitizeText(raw);
  fs.mkdirSync(path.dirname(destinationPath), { recursive: true });
  fs.writeFileSync(destinationPath, sanitized);
  return destinationPath;
}

export { projectRoot };
