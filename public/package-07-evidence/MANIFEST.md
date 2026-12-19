# Package 07 evidence manifest

- `review-center-demo.html` — portable rendered representation of the Review Center (no private data).
- Live authenticated rendering: covered by `tests/Feature/ReviewCenterPageTest.php`.
- Provider capability matrix and official references: `docs/ai-gbp-manager/PACKAGE-07-REVIEW-INTELLIGENCE.md`.
- Full suite result: 974 passed, 1 failed. The only failure is the known unrelated `MetricServiceTest` ARPU baseline.

External Google post and review-reply submission remain disabled and unverified
until an explicitly authorized destination is connected.
