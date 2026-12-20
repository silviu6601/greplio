import assert from 'node:assert/strict';
import { test } from 'node:test';
import { REDACTED, sanitizeHtml, sanitizeText } from './sanitize-evidence.mjs';

const unsafeFixture = `
<html>
<head><meta name="csrf-token" content="abc123csrfsecret"></head>
<body>
<form method="post">
  <input type="hidden" name="_token" value="formcsrfsecret">
</form>
<div wire:snapshot="{&quot;data&quot;:{&quot;tenant_id&quot;:44},&quot;memo&quot;:{&quot;name&quot;:&quot;profile-optimization&quot;}}" wire:effects="{&quot;html&quot;:&quot;...&quot;}">
  Rendered content stays visible.
</div>
<p>Contact the test account at tomtoe6600@gmail.com or r2owner@greplio.test.</p>
</body>
</html>
`;

const safeControl = `
<html>
<body>
<p>Radiant Plumbing, Air Conditioning, &amp; Electrical offers drain cleaning.</p>
<meta name="csrf-token" content="${REDACTED}">
<input type="hidden" name="_token" value="${REDACTED}">
<div wire:snapshot="${REDACTED}" wire:effects="${REDACTED}"></div>
</body>
</html>
`;

test('sanitizeHtml strips CSRF tokens, Livewire state and private identifiers', () => {
  const out = sanitizeHtml(unsafeFixture);

  assert.doesNotMatch(out, /abc123csrfsecret|formcsrfsecret/);
  assert.doesNotMatch(out, /tenant_id.*44/);
  assert.doesNotMatch(out, /tomtoe6600|r2owner@greplio\.test/);
  assert.match(out, /Rendered content stays visible/);
  assert.match(out, new RegExp(REDACTED.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
});

test('sanitizeText redacts private identifiers without breaking structure', () => {
  const out = sanitizeText('{ "contact": "tomtoe6600@gmail.com", "domain": "example.com" }');

  assert.doesNotMatch(out, /tomtoe6600/);
  assert.match(out, /"domain": "example.com"/);
});

test('safe control fixture survives sanitization unchanged', () => {
  assert.equal(sanitizeHtml(safeControl), safeControl);
});

test('rejects an intentionally unsafe fixture before export', () => {
  const unsafe = /<meta[^>]+name=["']csrf-token["'][^>]+content=["'](?!\[REDACTED\])[^"'\s]+["']/i;
  const after = sanitizeHtml(unsafeFixture);

  assert.doesNotMatch(after, unsafe, 'a populated CSRF token must not survive sanitization');
});
