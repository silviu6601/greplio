# GROWTH-06.1 implementation plan

The plan was fixed before product-code changes:

1. Inspect the signed-in DEV business, source, AI Brain task, scheduler and workers.
2. Reuse the Business Twin, stored opportunities, AI Brain `gbp_post_draft`, content
   record, policy guard, Posts & Calendar and owner-attention surface.
3. Add one hourly Laravel scheduled command and one queued per-location job.
4. Add a unique location/local-week generation row with pending, completed and failed
   states, a location-level serialization lock and bounded retry backoff.
5. Select one confirmed, non-declined offering deterministically. Rotate topic angles,
   avoid rejected/failed wording, prefer uncovered offerings and use only stored demand,
   ranking, competitor and website evidence.
6. Build the complete AI request from the Business Twin market language, localized
   category, confirmed services/products, verified facts, business history and selected
   evidence. Keep the active model and prompt unchanged.
7. Validate services, commercial claims, professional/medical claims, internal wording and
   contact channels before persisting.
8. Surface rationale, intended date and simple Preview, Edit, Approve privately, Decline
   and Postpone actions. Use the existing notification list and exact record links.
9. Provision four explicitly fictional QA businesses in an isolated DEV tenant. Run two
   consecutive weeks through the real scheduler, queue and Horizon path.
10. Independently evaluate content, inspect screenshots, correct defects, rerun affected
    tests and package evidence with every requirement individually represented.

No separate AI manager, content intelligence engine, scheduler, notification engine,
dashboard redesign or external publishing path was added.
