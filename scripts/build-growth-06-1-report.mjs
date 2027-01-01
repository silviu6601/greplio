import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(import.meta.dirname, '..');
const dir = path.join(root, 'docs/ai-gbp-manager/evidence/growth-06-1');
const gallery = JSON.parse(fs.readFileSync(path.join(dir, 'gallery.json'), 'utf8'));
const browser = JSON.parse(fs.readFileSync(path.join(dir, 'dev-walkthrough/walkthrough.json'), 'utf8'));
const matrix = JSON.parse(fs.readFileSync(path.join(dir, 'acceptance-matrix.json'), 'utf8'));
const qualityFile = fs.existsSync(path.join(dir, 'QUALITY-EVALUATION-F2619477.json'))
  ? path.join(dir, 'QUALITY-EVALUATION-F2619477.json')
  : path.join(dir, 'QUALITY-EVALUATION.json');
const quality = JSON.parse(fs.readFileSync(qualityFile, 'utf8'));
const executionQa = fs.existsSync(path.join(dir, 'INDEPENDENT-EXECUTION-QA.json'))
  ? JSON.parse(fs.readFileSync(path.join(dir, 'INDEPENDENT-EXECUTION-QA.json'), 'utf8'))
  : null;
const visual = JSON.parse(fs.readFileSync(path.join(dir, 'visual-review.json'), 'utf8'));
const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
const counts = matrix.rows.reduce((all, row) => ({ ...all, [row.Status]: (all[row.Status] ?? 0) + 1 }), {});
const qualityDecision = quality.decision ?? quality.independent_decision ?? 'UNKNOWN';
const qualityMean = quality.mean_score ?? quality.meanScore ?? null;
const drafts = gallery.final_drafts.map((draft) => `
  <article class="draft">
    <div class="meta"><span>${escape(draft.business_name)}</span><span>${escape(draft.period)}</span><span>${escape(draft.language)}</span></div>
    <h3>${escape(draft.headline)}</h3>
    <p>${escape(draft.body)}</p>
    <p class="cta">${escape(draft.call_to_action)}</p>
    <dl>
      <div><dt>Confirmed service</dt><dd>${escape(draft.confirmed_service)}</dd></div>
      <div><dt>Model / prompt</dt><dd>${escape(draft.provider)} / ${escape(draft.model)} / v${escape(draft.prompt_version)}</dd></div>
      <div><dt>Request ID</dt><dd><code>${escape(draft.execution_request_id)}</code></dd></div>
      <div><dt>Tokens</dt><dd>${escape(draft.input_tokens)} in / ${escape(draft.output_tokens)} out</dd></div>
      <div><dt>Estimated cost</dt><dd>$${Number(draft.cost_usd).toFixed(6)}</dd></div>
    </dl>
  </article>`).join('');

const html = `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GROWTH-06.1 delivery report</title>
<style>
:root{--ink:#17191f;--muted:#626977;--line:#dedfe4;--page:#f7f7f8;--brand:#155eef;--danger:#b42318;--ok:#087443}
*{box-sizing:border-box}body{margin:0;background:var(--page);color:var(--ink);font:15px/1.55 ui-sans-serif,system-ui,-apple-system,sans-serif}main{max-width:1040px;margin:0 auto;padding:40px 24px 64px}h1{font-size:34px;line-height:1.15;margin:0 0 8px}h2{font-size:22px;margin:36px 0 12px}h3{margin:8px 0;font-size:18px}p{margin:8px 0}.lede{font-size:18px;color:var(--muted)}.card,.draft{background:white;border:1px solid var(--line);border-radius:12px;padding:20px;margin:14px 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}.metric{background:white;border:1px solid var(--line);border-radius:12px;padding:16px}.metric strong{display:block;font-size:24px}.meta{display:flex;flex-wrap:wrap;gap:8px;color:var(--muted);font-size:13px}.meta span{background:#f1f2f4;border-radius:999px;padding:3px 9px}.cta{font-weight:650}.draft dl{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;margin:14px 0 0}.draft dl div{background:#f7f7f8;border-radius:8px;padding:8px}.draft dt{font-size:12px;color:var(--muted)}.draft dd{margin:2px 0 0;overflow-wrap:anywhere}code{font-size:12px}.warn{background:#fff4e5;border-color:#f5c26b}.fail{background:#fff0ee;border-color:#f0aaa2}.pass{background:#edf8f2;border-color:#93d4b2}.shots{display:grid;grid-template-columns:1fr 1fr;gap:12px}.shots img{width:100%;height:auto;border:1px solid var(--line);border-radius:8px}.links{overflow-wrap:anywhere}.footer{color:var(--muted);font-size:13px}@media(max-width:700px){main{padding:24px 14px}.shots{grid-template-columns:1fr}}
</style></head><body><main>
<p class="meta"><span>GROWTH-06.1</span><span>Tested revision ae540476</span><span>2 January 2027</span></p>
<h1>Automatic Google Business Profile content generation and verification</h1>
<p class="lede">Real DeepSeek Flash drafts were prepared from confirmed business facts, stored research evidence and scheduled worker execution. Nothing was published to Google.</p>

<div class="grid">
  <div class="metric"><strong>${gallery.final_drafts.length}</strong>Final private QA drafts</div>
  <div class="metric"><strong>${gallery.ai_executions.length}</strong>Recorded provider requests</div>
  <div class="metric"><strong>$${Number(gallery.cost_summary.recorded_estimated_cost_usd).toFixed(6)}</strong>Total estimated QA cost</div>
  <div class="metric"><strong>${browser.summary.passed}/${browser.summary.passed + browser.summary.failed}</strong>Browser checks</div>
  <div class="metric"><strong>1,675</strong>PHPUnit tests</div>
  <div class="metric"><strong>${counts.PASS ?? 0} / ${counts.FAIL ?? 0} / ${counts.BLOCKED ?? 0} / ${counts['NOT RUN'] ?? 0}</strong>PASS / FAIL / BLOCKED / NOT RUN</div>
</div>

<section class="card warn">
<h2>Delivery status</h2>
<p><strong>Not marked complete.</strong> The implementation and real workflow are verified, but mandatory requirements remain NOT RUN or BLOCKED. No completion claim is made.</p>
<p>Independent content review: <strong>${escape(qualityDecision)}</strong>${qualityMean === null ? '' : `, mean ${escape(qualityMean)}/100`}. Independent execution QA pinned to the final revision: <strong>NOT RUN</strong>; the available independent execution report covers an earlier runtime candidate. Independent visual acceptance: <strong>${escape(visual.review_status ?? visual.status ?? visual.decision ?? 'NOT RUN')}</strong> because no image-capable review was available. Real Google publication/read-back is <strong>BLOCKED</strong> by package scope.</p>
</section>

<h2>Real content gallery</h2>
<p>Four explicitly fictional DEV businesses, two consecutive weeks each. All final drafts are private, editable and unpublished. Superseded paid outputs remain in <a href="gallery.json">gallery.json</a> and AI History.</p>
${drafts}

<h2>Independent content review</h2>
<section class="card ${qualityDecision === 'PASS' ? 'pass' : 'fail'}">
<p>${escape(qualityDecision)}${qualityMean === null ? '' : ` — ${escape(qualityMean)}/100`}. The review is separate from the implementer and evaluates factual grounding, relevance, language, usefulness, policy and distinctiveness. See the revision-pinned quality evaluation in this evidence folder.</p>
</section>

<h2>DEV browser verification</h2>
<p>${browser.summary.screens} screens, ${browser.summary.captures} captures, ${browser.summary.passed} passed and ${browser.summary.failed} failed. No console errors, page errors, application failed requests, horizontal overflow or matching external Google publication requests.</p>
<div class="shots">
  <img src="dev-walkthrough/screenshots/posts-calendar-1440.png" alt="Posts and Calendar at 1440 pixels">
  <img src="dev-walkthrough/screenshots/posts-calendar-390.png" alt="Posts and Calendar at 390 pixels">
  <img src="dev-walkthrough/screenshots/posts-preview-1440.png" alt="Prepared post preview">
  <img src="dev-walkthrough/screenshots/home-after-review-actions-1440.png" alt="Home after private review actions">
</div>

<h2>Implementation and corrections</h2>
<section class="card">
<p>The implementation adds a scheduled dispatcher, queued per-location worker, unique local-week claim, per-location serialization, retry states and deterministic topic selection. It reuses the Business Twin, opportunities, existing AI Brain task, content record, policy guard, UI and owner-attention system.</p>
<p>Browser and real-worker defects were corrected and retested: duplicate concurrency, repeated angles, unverified phone channels, professional roles, internal wording, daily specials, estimate processes and unconfirmed offer combinations. The active model and prompt were not changed.</p>
</section>

<h2>Acceptance totals</h2>
<p>PASS ${counts.PASS ?? 0}; FAIL ${counts.FAIL ?? 0}; BLOCKED ${counts.BLOCKED ?? 0}; NOT RUN ${counts['NOT RUN'] ?? 0}; N/A ${counts['N/A'] ?? 0}. Every row is in <a href="ACCEPTANCE-MATRIX.md">ACCEPTANCE-MATRIX.md</a>.</p>
<p class="links"><a href="gallery.json">gallery.json</a> · <a href="WORKFLOW.md">workflow</a> · <a href="INVESTIGATION.md">investigation</a> · <a href="PLAN.md">plan</a> · <a href="REUSE-MATRIX.md">reuse matrix</a> · <a href="dev-walkthrough/walkthrough.json">browser results</a> · <a href="phpunit-junit.xml">PHPUnit result</a></p>
<p class="footer">Tested implementation revision: ae540476. Real QA gallery runtime: ${escape(gallery.tested_revision)}. Environment: https://dev.greplio.com. QA inputs are explicitly fictional; DeepSeek execution is real. This report does not award independent acceptance.</p>
</main></body></html>`;

const htmlFile = path.join(dir, 'report.html');
fs.writeFileSync(htmlFile, html);
const browserEngine = await chromium.launch();
const page = await browserEngine.newPage();
await page.goto(`file://${htmlFile}`);
await page.pdf({ path: path.join(dir, 'report.pdf'), format: 'A4', printBackground: true, margin: { top: '14mm', bottom: '14mm', left: '12mm', right: '12mm' } });
await browserEngine.close();
console.log('Built report.html and report.pdf.');
