# Reviews of the final revision (25 December 2026)

Three separate reviewer agents, each covering two of the six areas. They are agent reviews, **not independent acceptance**, which remains with the owner and ChatGPT. Reviews started on commit 9541c628; the fixes were re-reviewed and are in commit 691d3f61.

| Areas | First round | After fixes |
|---|---|---|
| Factual accuracy and evidence; commercial relevance and keyword selection | 5 blockers: unmeasured searches stated as zero rankings; an apology drafted for a five-star review; "does not mention" said of a listed service; a music shop photo list for a florist; an excluded job search inside a priority | No blockers |
| Security and authorization; complete customer journey | 1 blocker: an existing account signing in from a report was sent to the home page. A second round found 1 blocker in the duplicate-build fix: a third visitor could stay "preparing" | No blockers |
| Visual and functional | 1 blocker: evidence and technical-report links were dead in every downloaded copy | No blockers |

The waiting-visitor success path was checked by reading the code in review; a test was added afterwards.

## Minor findings left open

- The bakery technical report has one sentence with a missing subject ("shows Friday, Saturday, and Sunday…").
- The auto repair card "Your profile mentions 'repair'" for "auto repair near me" says little.
- A new social-login registrant lands on the thank-you page; the report is in the account menu.
- The "How this calculation works" tap target is small on mobile.

## Closure review (27 December 2026)

Same three reviewer agents, on commit 4d80ed03 and the fixes on top of it.

| Area | Found | After fixes |
|---|---|---|
| Facts and commercial relevance | 2 blockers: a music shop told to list guitar picks as a Google service; the same catering gap in two priorities | No blockers |
| Security and journey | No blockers; 2 side notes (re-run grids missing from the budget ledger; a waiting copy stranded by revocation), both fixed | No blockers |
| Visual and functional | No blockers; 1 note (hotel told to add a Google service), fixed | No blockers |

Saved reports past the public link: now kept for the owner until the data retention date, and the per-address cap closes the shared-limit item listed above. The last wording fixes (hotel field, checkbox sentence, catering rank) were covered by the final test and browser runs, not by another review round.

## Activation and commercial review (27 December 2026, second pass)

Agent reviewers, not owner or ChatGPT acceptance, and not customer feedback.

| Area | Found | After fixes |
|---|---|---|
| Prompt output quality | 4 failures (hours, website, headline, posts) and 1 in discovery | See `ai-prompts.md` |
| Facts and geography (2f0cdaa0) | 2 blockers: auto repair replies misdescribed; model reasoning in the dentist report. Plus two radius purchase gaps | No blockers |
| Owner comprehension (rendered pages) | 8 clarity problems | 3 fixed: florist headline above unavailable cards, meaningless photo step, no "free today" line |

Still open from the comprehension pass and the facts review (not blockers):

- What is available today versus planned is repeated and hard to take in at the offer section.
- "Needs verification · 0% of this area verified" reads like a failure.
- Some assessment notes are stiff; the detailed report shows internal labels (r2, p4) and one reasoning sentence on the dentist.
- The barbecue hours disagree with its website; the collection fell in Christmas week, so the caveat should be checked.
- Scores moved a few points when tasks were judged again; that is not a change in any business.
- A rolled-back prompt with no earlier version still runs as the latest draft on DEV.
