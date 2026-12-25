# Reviews of the final revision (25 December 2026)

Three separate reviewer agents, each covering two of the six areas. They are agent reviews, **not independent acceptance**, which remains with the owner and ChatGPT. Reviews started on commit 9541c628; the fixes were re-reviewed and are in commit 691d3f61.

| Areas | First round | After fixes |
|---|---|---|
| Factual accuracy and evidence; commercial relevance and keyword selection | 5 blockers: unmeasured searches stated as zero rankings; an apology drafted for a five-star review; "does not mention" said of a listed service; a music shop photo list for a florist; an excluded job search inside a priority | No blockers |
| Security and authorization; complete customer journey | 1 blocker: an existing account signing in from a report was sent to the home page. A second round found 1 blocker in the duplicate-build fix: a third visitor could stay "preparing" | No blockers |
| Visual and functional | 1 blocker: evidence and technical-report links were dead in every downloaded copy | No blockers |

The waiting-visitor success path was checked by reading the code in review; a test was added afterwards.

## Minor findings left open

- The hotel report's competitor table says "of 300" although one search has 96 measured places.
- The bakery technical report has one sentence with a missing subject ("shows Friday, Saturday, and Sunday…").
- The auto repair card "Your profile mentions 'repair'" for "auto repair near me" says little.
- The restaurant report ranks a single slow page load above the catering gap.
- A claimed report still expires after the public lifetime (14 days by default), and the connect page does not say so.
- A new social-login registrant lands on the thank-you page; the report is in the account menu.
- The shared daily cap on typed-entry checks can be used up by someone holding about 15 report links.
- A report revoked while it is being built can have files written again until the hourly purge; access stays blocked.
- The "How this calculation works" tap target is small on mobile.
