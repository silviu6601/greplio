# GROWTH-06.1 delivery evidence

Tested implementation revision: `ae540476`
Environment: `https://dev.greplio.com`
Package status: **NOT COMPLETE — independent acceptance is not granted**

This package verifies automatic, private weekly Google Business Profile draft
generation using the existing Business Twin, growth opportunities, AI Brain
task, content records, policy guard, scheduler, queue worker and Posts &
Calendar UI.

## Result

- Full PHPUnit: 1,675 tests, 9,567 assertions, 0 failures.
- Acceptance-validator Node tests: 17 passed.
- Authenticated DEV browser: 11 screens, 44 captures, 23/23 checks.
- Real DeepSeek Flash QA gallery: 8 current drafts, two consecutive weeks for
  four explicitly fictional businesses.
- Independent content quality: PASS, mean 89.875/100, no hard grounding failure.
- Total recorded correction-inclusive AI cost: `$0.005299`.
- Final eight-draft gallery cost: `$0.000991`.
- External Google publications or profile modifications: 0.
- Acceptance matrix: 204 PASS, 3 NOT RUN, 1 BLOCKED, 0 FAIL.

The matrix covers every numbered requirement individually. The three NOT RUN
rows are:

1. `12.1.25`: no independent execution report pinned to the final
   `ae540476` runtime revision; the available independent execution report
   covers the earlier runtime candidate.
2. `12.1.26`: the independent reviewer could not accept images, so no visual
   acceptance or defect verdict exists.
3. `14.1.17`: a committed evidence file cannot contain and verify its own
   future commit hash; the implementation commits are pushed and the evidence
   commit is verified after creation.

Real Google publication/read-back (`11.1.9`) remains BLOCKED by the package
scope and is recorded as such.

## Main artifacts

- [Acceptance matrix](ACCEPTANCE-MATRIX.md)
- [Investigation](INVESTIGATION.md)
- [Implementation plan](PLAN.md)
- [Architecture reuse](REUSE-MATRIX.md)
- [Workflow](WORKFLOW.md)
- [Real content gallery](gallery.json)
- [Independent content quality — current revision](QUALITY-EVALUATION-F2619477.md)
- [Independent execution QA — earlier runtime candidate](INDEPENDENT-EXECUTION-QA.md)
- [Visual review — NOT RUN](visual-review.json)
- [Browser results](dev-walkthrough/walkthrough.json)
- [HTML report](report.html)
- [PDF report](report.pdf)

The current tested browser and automated artifacts are pinned to `ae540476`.
The gallery was generated on `f2619477`; `ae540476` changes only regression
test assertions and does not change the content-generation runtime.

## Corrected defects

The real scheduler, worker and independent review exposed and corrected:

- concurrent workers selecting the same topic;
- repeated consecutive-week angles;
- unverified contact channels;
- invented professional roles or treatment frequency;
- internal “confirmed service” wording;
- unsupported daily specials, estimate processes, menu combinations and
  dine-in assumptions;
- superseded-topic retry and deduplication behavior;
- direct review actions and exact notification links.

No active runtime model or prompt version was changed. All published-looking
content in the QA gallery is private and unpublished.
