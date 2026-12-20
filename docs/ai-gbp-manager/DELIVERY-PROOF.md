# Greplio delivery and independent verification

Effective 19 December 2026. Applies to customer-facing implementation work. Use the existing release order and checkpoint register. Preserve past decisions. Document-only changes need a diff and read-back, without fabricated runtime evidence.

## Keep the finish line fixed

1. **C0 · Define** one owner outcome and list the explicit requirements as stable IDs before coding. Give each a short acceptance check. Record the starting SHA, environment, test cases and exclusions. Update the same checklist through delivery. New suggestions go to BACKLOG.md unless they expose a genuine blocking defect.
2. **C1 · Demonstrate** the actual user journey and a failure or no-action case. Use ordinary permissions and the normal UI, including navigation, clicks, saved state after refresh, and the final customer-visible result. For a public audit start logged out with listing selection. For a connected flow use an authorized test account and verify location and tenant isolation. No unauthorized publication, account changes, charges or messages.
3. **C2 · Deliver** the working code plus the sanitized evidence below. Push both to the current project branch. A local filename, a digest, a test count, a mock-up or an expired link cannot demonstrate delivery.
4. **C3 · Independently verify** the exact candidate. A reviewer separate from the implementer opens all links and actual HTML, inspects screenshots and PDF, verifies the ZIP and traces each essential claim back to evidence. Repeat the main workflow independently where accessible. Recompute at least one decisive figure per measured case. Record what was actually observed, differences and unverified steps. Do not copy the implementer's verdict.
5. **C4 · Decide** in RELEASE-CHECKPOINTS.md. Record functional completeness, quality acceptance and production readiness separately. The implementer never awards acceptance. Move to the next authorized scope after independent functional clearance. Missing essential functionality, missing proof of the core path, materially false recommendations, broken journeys, privacy, security, billing or authorization failures block clearance. Consolidate blockers into one bounded follow-up. Send polish and nonblocking edge cases to the backlog. Missing evidence alone calls for evidence recovery first.

During feature construction, the independent functional decision governs progression. Keep the 90/100 target for the dedicated quality review before production readiness. An untested live capability remains unverified and cannot be sold as working. No review gate waives critical safety, truthfulness or access controls.

## Minimum real evidence

- For each new or materially changed business journey, exercise at least one genuine business end to end using fresh authorized provider data where required and one contrasting case such as a sparse listing or healthy business. Existing release-specific sample requirements still apply. Use retained genuine inputs to replay unchanged paths and label original observation dates. Never substitute fixtures for real validation. If blocked by access or budget, report the exact missing proof and continue authorized checks. Preserve spending controls.
- Capture actual desktop (1440px) and mobile (390px) browser screenshots of the starting state, decisive interaction and final result. Include the whole report and legible section details when applicable. Check 320px and 768px too. Reuse a capture for multiple checks. For a state change, show before, after and persistence on reload. For photo features use genuine permitted business images, identify the source and verify the resulting display. No fabricated screens or generated substitutes.
- Record the operator separately from the data source. Use **automated browser**, **manual tester** or **observed business owner**. A real listing or test account does not prove a real owner used the product. For an owner claim, include consented anonymized observation notes with task, assistance, time, outcome and friction. Schedule owner validation at pilot stage. Never invent users, testimonials or consent.
- Include real application-generated standalone HTML and corresponding PDF for report work, a concise redacted source trace, relevant actual AI output, test logs including failures, and provider/AI costs. Record environment, tested application SHA, deployed SHA if known, UTC time, business or safe case identifier, snapshot, measurement period and evidence origin. Separate fresh runs, replays, local app, DEV and external read-back.

## GitHub handoff

Commit application changes first. Test that revision. Use a separate evidence commit under
`docs/ai-gbp-manager/evidence/<release>/<date>-<tested-short-sha>/`.
Keep older evidence intact. Reference this folder from REVIEW-INDEX.md. If code changes after capture, retest affected checks on the new revision. Never label the documentation commit as the tested build.

Include a short README.md, manifest.json, checksums.sha256 and the actual sanitized review files. The manifest maps every requirement to expected and observed behavior, pass/fail/blocked/untested, evidence paths, data origin and operator. One file can prove several checks. Keep readily viewable HTML and PNGs outside the ZIP as well. Include a downloadable ZIP of the sanitized results, checksum listed separately. For size limits use approved private project artifact storage for large binaries with a pinned Git index and a durable permitted fallback. Preserve signed DEV delivery when available and record any deployment gap.

Only commit content permitted for retention and sharing. No secrets, signed access tokens, private customer data, unsanitized provider payloads, database dumps or restricted imagery. Mask sensitive areas without changing the result and document redactions. Withhold restricted files and document how authorized reviewers can inspect them safely. Never place private evidence under public web assets.

After pushing, read back the remote commit, fetch the files using reviewer-equivalent access, verify checksums, open the archive and check content and identity. Provide full commit-pinned HTTPS links to the code, evidence index, standalone reports, screenshots, PDF, logs and ZIP. Include expiration for temporary links. Report inaccessible items explicitly. The owner must be able to download the results and the reviewer must be able to inspect them.

## Checklist to copy into each evidence README

| ID | Owner task and expected result | Observed result | Evidence path | Status |
|---|---|---|---|---|
| REQ-01 | Replace with one actual requirement | Pending | Pending | Untested |

**Implementation handoff:** tested SHA, environment, operator, business cases, test counts, costs, blockers, deferred backlog IDs and remote verification.

**Independent review only:** reviewed SHA, checks reproduced, evidence gaps, functional decision, quality status, production status and next scope.

## Specific instructions and proof for each feature

As of 20 December 2026, write each implementation prompt with explicit feature requirements, entry route/page, operator action, expected UI result, expected persisted state, relevant negative case and named evidence. See [Remaining delivery plan and proof matrix](REMAINING-DELIVERY-PLAN.md) for the next release scopes. For every materially changed workflow, capture distinct actual browser screenshots before, during the decisive interaction where feasible, after, and after reload for persisted state. Inspect screenshots for errors and mismatched states; compare hashes so a duplicate image cannot be presented as evidence of a separate transition. Use assertions or sanitized before/after state where the UI is legitimately identical. Link the actual application-generated HTML for affected screens and reports, and provide the PDF where applicable. Use genuine data, clearly distinguish simulated connected state from authorized provider operations, and document the expected and observed result per requirement. No additional quality loop for P2/P3 while essential functionality remains unfinished.

## Prove each feature while building it

At C0 state what could disprove the feature's main claim. At the first working
version run one representative case through the real application and inspect
the result before expanding dependent work. Compare against a contrasting
case. If the result contradicts the intended behavior, fix the shared cause
before building on it. If access is blocked, mark that claim unverified and
continue independent work. Reuse these runs for C1–C3.

For features that depend on the kind of business, maintain a small reusable
set of dated, permitted real business examples across industries. Keep the
authorized DEV account for authentication and live integration checks. For
development, replay real public observations in isolated test locations with
simulated connections and external writes disabled. Record which inputs are
observed, which decisions are simulated and which results the app generated.
Never present replay as ownership, live synchronization or owner feedback.

- For business recommendations, compare at least two relevant industries
  when claiming cross-industry behavior. For example, compare a plumbing
  service gap with a restaurant where that recommendation is irrelevant.
  Include a no-action or missing-data case. Check both what appeared and
  what was correctly withheld. Compare actual competitors within the same
  market and search intent. Trace a decisive value to the original observation.
- For each measured case link a readable application-generated HTML result
  and sanitized JSON for the same case, snapshot and build. Include inputs,
  decision reasons, exclusions and resulting actions. Check UI and JSON agree.
  For AI features inspect the actual generated output against verified facts.
- For backend-only rules use named tests, observed state transitions and
  a negative control. For external effects require authorized readback before
  claiming success. For claims of customer impact require measured outcomes
  over a stated period. A saved draft proves drafting only.

Use the existing checklist and manifest. One run can cover several IDs.
Do not require unrelated industries, paid calls or screenshots for changes
whose correctness does not depend on them. Explain any inapplicable proof.
