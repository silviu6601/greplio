# GROWTH-06.1 scheduler and queue evidence

The additive generation-state migration ran on DEV. The running Laravel scheduler listed:

- `greplio:dispatch-weekly-post-drafts` hourly for eligible connected businesses.
- A development-only iteration for the explicitly fictional QA tenant.
- The normal weekly cycles and pre-existing collection commands remained intact.

Before QA generation, Horizon was terminated so the process manager restarted long-lived
workers on the current code. The real scheduler and Horizon workers then processed the
queued jobs. `gallery.json` records eight final completed local-week claims, two per
fictional location, and the final content records.

The first real run exposed a cross-week concurrency defect. A per-location lock now
serializes automatic generation before claim or AI invocation. The affected fictional
attempts were retained as corrections and retried through the same path.

After completion, the fictional locations were paused. Two dispatcher runs for the
completed period reported zero queued jobs. One unique generation row and one final
content record remained for each fictional location/week.

No scheduler or queue path can publish to Google. The generated content remains private
and the existing publication-disabled boundary remains active.
