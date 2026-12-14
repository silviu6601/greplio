# Package 01C — Business Understanding Intelligence: Evaluation, HTML Improvement and Acceptance

Date: 2026-12-14. Branch: `refactor/ai-gbp-manager`. This package completed the
validation and Business Overview presentation work for Package 01. Package 01
remains `Awaiting independent acceptance`; this record does not self-award
independent acceptance.

## 1. Starting and final revisions

- Starting revision: `4c6a3847e9654e1bbe001f022fb435aad6dc3496`.
- Final revision: recorded in Git history after the Package 01C push.
- Remote: `git@github.com:silviu6601/greplio.git`, branch
  `refactor/ai-gbp-manager`.

## 2. What was verified

- Public audits, connected audits and the paid AI Manager consume the shared
  `BusinessUnderstandingService` contract. Connected/paid evidence boundaries
  remain separated; public reports contain no private connected-profile fields.
- `BusinessContextService` enrichment, `BusinessFact` provenance, freshness,
  tenant isolation and epistemic statuses were re-checked through the existing
  feature/unit coverage (`BusinessUnderstandingEnrichmentTest`,
  `ConnectedFreeAuditTest`, `BusinessAiManagerFoundationTest`,
  `ProspectReportPresentationTest`, `BusinessGrowthIntelligenceTest`).
- The Admin AI Brain migration was applied locally: `business_understanding` v4
  and `business_assessment` v2 are active; `business_understanding` v4 uses the
  configured generation route without a provider pin.
- `business_growth` remains unregistered/dormant; `GrowthIntelligence` keeps
  its deterministic fallback for Package 06. The `profile_optimization_audit`
  gpt-5.2 pin was not changed.
- `MetricServiceTest` ARPU failure reproduced in the full suite: `10.0`
  expected vs `0.51` actual. It is unrelated to Package 01 and unchanged from
  the pre-existing baseline.

## 3. Live generation

The real application pipeline (`greplio:replay-intelligence`) generated new
analytical revisions from retained evidence for:

- La Umbreluțe, report `9760257c-82e0-4a85-92d7-937d7f9146f1`.
- Downtown Dental - Loop, Blue Bottle Coffee, The Berghoff Restaurant, Deljo
  Heating Cooling & Plumbing, Roto-Rooter Plumbing & Water Cleanup, North Center
  Auto Service, Hotel Chicago Downtown, Charles Ifergan Salon, Village West
  Veterinary and Cramer-Krasselt.

No provider research was repeated. The measured generation calls are recorded
in `costs-generation.json` in the evidence archive.

## 4. Independent evaluation

The evaluator used `deepseek-v4-pro`, a separate model from the
`deepseek-flash` generator, with the Package 01A rubric and full evidence
context. The first attempt used insufficient evidence context and was
discarded; the full-evidence run is authoritative.

Overall average: **91.8/100**, zero critical failures.

| Business | Overall |
| --- | --- |
| La Umbreluțe | 94 |
| Downtown Dental - Loop | 94 |
| Blue Bottle Coffee | 92 |
| The Berghoff Restaurant | 92 |
| Deljo Heating, Cooling & Plumbing | 91 |
| Roto-Rooter Plumbing & Water Cleanup | 90 |
| North Center Auto Service | 95 |
| Hotel Chicago Downtown | 92 |
| Charles Ifergan Salon | 96 |
| Village West Veterinary | 92 |
| Cramer-Krasselt | 82 |

Remaining weaknesses are documented in
`evaluation/package-01c-evaluation-full-evidence.json`; they are non-critical
and mainly concern hypotheses that should be confirmed and a small number of
owner questions that could be slightly more targeted. No critical evidence,
privacy, authorization or capability failure was found.

## 5. Business Overview HTML improvement

`ProspectReportPresentation::businessOverview()` now composes a deterministic,
plain-English Business Overview from the shared 12-dimension understanding:

- A short lead grounded in the generated summary.
- Fact rows with human-readable provenance labels: `Confirmed`,
  `From public listing` / `From your profile`, `Likely, needs confirmation` and
  `Not confirmed`.
- "What customers likely consider" from `how_customers_choose` and
  `customer_information_needs`.
- "What is still uncertain" from the validated gap and limitation set.

HTML and PDF render the same content. The customer-decision reading was moved
from the later "What I found" section into the Business Overview so the owner
sees the understanding in context. Long values now wrap correctly, and
tracking-keyword rendering has a safe fallback for older reports.

## 6. Regression

- Targeted: 6 passed, 44 assertions
  (`BusinessUnderstandingServiceTest`, `BusinessUnderstandingEnrichmentTest`).
- Focused integration: 50 passed, 346 assertions.
- Full suite: 910 passed, 4,134 assertions, 1 unrelated baseline failure
  (`MetricServiceTest` ARPU: expected `10.0`, actual `0.51`).

## 7. Verified URLs

New La Umbreluțe report:

`https://dev.greplio.com/prospect/report/waW0ndgvdsbBcUHpbgI1ZCTOfzTreMdKRLWrzfdJqlEv3OP84k56wxuycb4FB7uq`

Previous La Umbreluțe report:

`https://dev.greplio.com/prospect/report/wA69ugHmvtoo0OjiWxZlPUlV4Isd4Uxxz0Y1U1u4oe8n765X7HWTo4MnAfT3YkUP`

Representative cross-industry reports:

- Dental:
  `https://dev.greplio.com/prospect/report/S6P5l408CKXWpgvjOHKdoYWeBdhDfqoGphvKvtIIeLVSAfFXBCIf3bq0p63E9VtC`
- Coffee:
  `https://dev.greplio.com/prospect/report/O2uxYfISjiLCocey3F77ze2g7Od0SEOBqpSsZVuDqJuu3cB66FxiQL9RPH1Lrrhk`
- Restaurant:
  `https://dev.greplio.com/prospect/report/W7onSppGUIiXuoLGAQc0ZhsqI2fBv0xinyc9xcLirGaBpMHEVALJAQ1GPnMGmtYY`
- HVAC:
  `https://dev.greplio.com/prospect/report/HDxYZQtXWneT7rLzipTSqCG8f7xa2ULpHiYxrnni6IyXrTxMl7EDeoSf1aaB34ul`
- Plumbing:
  `https://dev.greplio.com/prospect/report/MMwHXMeozMR2fSGUUk1zTonth4LXR2mPNLVtNkGSN35uD47kmp03U7iaXWr0UZ0c`
- Auto repair:
  `https://dev.greplio.com/prospect/report/aQQCjVaIJMXDmr3uaanfOEgcadyMmhAqH0fxaW4Ef1sLLZIJa4si3akCTBaLyYgA`
- Hotel:
  `https://dev.greplio.com/prospect/report/vnLfbe86YqQto46Xx3qY2BiWPkPl5e1chU0EnPa45I0SLiyERhEvHGAcLMQ4JF8y`
- Salon:
  `https://dev.greplio.com/prospect/report/sYPidfofKOP8OLUSjRCeEn5kwbIiEhjBJQ1Gl3vjcGvcXJiRr2qZOBaGrqKVMKN7`
- Veterinary:
  `https://dev.greplio.com/prospect/report/wtTJ2CekVb7Oqt59XTRbWxeYY4VKlBGgFwzfIqZ3AcQkGC1rjMrHMIH8PMkASSmG`
- Marketing agency:
  `https://dev.greplio.com/prospect/report/sWBW92UDIDzILtxvv0Zmhb2h6kbU1wWPEP7P6v0H5jdBOQi16oSzmnkpSAhCpGUc`

Evidence archive (signed, expires 7 days from generation):

`https://dev.greplio.com/evidence/download/greplio-package-01c-business-understanding.zip?expires=1797815228&signature=8fb561fd45ea12fdd15e7724c48647db59e02af0cec0eec2974d6ebab4310c6e`

## 8. Costs

Measured development AI cost:

- Generation (`deepseek-flash`, 22 calls): `$0.076964`.
- Independent evaluation (`deepseek-v4-pro`, 11 final calls): `$0.097924`.
- Discarded first evaluation attempt successful rows: approximately `$0.061`
  returned cost data; two truncated attempts did not return a cost. See
  `costs-evaluation.json` for the authoritative final run.

Estimated normal production cost is unchanged: each new public audit remains
bounded by the existing per-report and per-feature cost controls. Development
spend is separate from production budget controls.

## 9. Known limitations

- Connected audits still lack public review texts, so connected review themes
  remain unavailable until Package 04.
- `business_growth` remains dormant for Package 06.
- The previous live report uses the current presentation shell because old
  reports are immutable in data but are rendered with current templates; the
  retained original HTML artifact is included in the evidence archive for an
  exact before comparison.
- Cramer-Krasselt scored 82/100, below the package target, because some owner
  questions were less targeted than ideal. This is a non-critical weakness and
  is documented for Package 06 downstream-question reuse.

## 10. Scope confirmation

No application functionality beyond the documented Package 01 presentation and
integration work was modified. No production AI prompt, provider configuration,
budget cap, Google write, deployment of unrelated changes or Package 02 work
was performed. Package 01 remains awaiting independent acceptance.
