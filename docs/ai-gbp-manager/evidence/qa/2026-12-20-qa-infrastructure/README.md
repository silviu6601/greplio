# Greplio QA infrastructure evidence

Date: 20 December 2026

Implementation revision: `1c644a52cda6c51aaeb6dc30f61d24dd3dd1c65d`
(starting revision after sync: `e57b1857247c08392eae4f35bc39b847d3944b8a`).

This folder is the evidence for the QA infrastructure package. It includes:

- Actual application browser screenshots at desktop 1440px and mobile 390px.
- Application-generated HTML for the public audit, profile growth plan and
  content manager.
- Accessibility (axe-core) results.
- Doctor output, test logs and visual-review records.
- Automated validation of the known R2 defects and a healthy fixture.

The connected location is the local, clearly-labelled simulated R2 location
(user 88, tenant 44, location 75). No live Google writes, review replies,
messages or charges were performed. Live OAuth and DEV HTTPS remain open.

## Visual review status

The environment model cannot accept image input, so visual layout findings are
not self-verified. Deterministic rendered-text findings are recorded in
`qa-visual-review/visual-review.json`; independent visual acceptance remains
mandatory and open.
