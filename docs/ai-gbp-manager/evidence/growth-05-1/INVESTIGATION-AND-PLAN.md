# GROWTH-05.1 — investigation and implementation

## Baseline

The connected QA clinic held 45 competitor profiles, three measured Maps searches,
seven service candidates and two category questions. No verified Google profile
improvement existed. The execution infrastructure (BusinessAction, authorization,
payload building, stale-proposal protection, read-back verification, simulated
execution) was already present and is reused unchanged.

## Gaps found and fixed

1. **Owner questions.** Related Romanian treatment searches became separate
   offerings. `OpportunityCandidates` now clusters generic service heads such as
   `tratament`/`treatment`/`service` so one question is asked with the alternate
   wordings kept as evidence. Navigational candidates (street/district, university,
   hospital) are rejected deterministically.
2. **Service inventory.** The Services screen was a single flat list plus the old
   profile table. It now shows three sections (Currently on Google, Services you
   offer that are not yet on Google, Suggested services requiring your
   confirmation), prepared changes, and custom add. A confirmation persists the
   decision and immediately attempts the supported service-list improvement.
3. **Categories.** The two category questions were only visible in Growth
   Opportunities. They are now also shown and answered on Categories through the
   same persisted opportunity records.
4. **Comparison counts.** The competitor comparison summary now separates the
   total comparable businesses with a category/service from how many appeared in
   the top three.
5. **Notifications.** The generic "which services do you offer" question was
   removed (the inventory owns it), and the services/categories profile topics no
   longer double-count alongside the dedicated screens.

## Deliberately unchanged

- No new engine, table, model, provider or prompt.
- Publishing remains disabled; no live Google write was attempted.
- The existing description-draft flow and bundle.social adapters were inspected and
  reused, not rewritten.
