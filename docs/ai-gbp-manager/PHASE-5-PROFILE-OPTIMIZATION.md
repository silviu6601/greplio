# Phase 5 — Intelligent Google Business Profile Optimization

Date: 2026-12-02. Phase 5 is read-only until a customer approves one exact
proposal and a separately authorized execution is triggered.

## Architecture

```text
Connected Google location
        |
        +--> bundle.social authorized profile read --> temporary snapshot
        |
        +--> DataForSEO public observation ----------> identity match gate
                                                         |
                                                         v
                                              Profile Optimization Intelligence
                                                         |
                                                         v
                                      evidence-backed actions and growth plan
                                                         |
                                      exact customer approval via signed link
                                                         |
                                     deterministic validation + stale check
                                                         |
                                           provider write + read-back verification
```

The shared `profile_optimisation` module in the Central Admin AI Brain owns
research, approved knowledge and prompt versions. Each location owns its
snapshot, audit, plan, proposals and execution history.

### Phase 5B reuse boundary

`ProfileAnalysisEngine` is the single read-only analysis engine for both:

- the connected Profile Optimization feature implemented in Phase 5;
- the future no-login Prospect Intelligence feature in Phase 5B.

The shared boundary accepts a `ProfileAnalysisContext` containing authorized
profile data when available, matched public observations, facts, capability
states, registered actions and approved knowledge. It has no dependency on a
tenant, connected location, customer request or profile-write model.

The engine owns:

- deterministic authorized/public comparison;
- evidence and action identity validation;
- connected current-value hashing;
- structured prompt composition and AI budget reservation;
- structured opportunity output validation.

Phase 5's connected adapter persists the result as an audit, growth plan,
approval and executable proposal. A future Phase 5B adapter can use the same
engine with public-only context and persist a prospect report separately.

Phase 5B still requires its own registered `Prospect Intelligence` module for
research, report presentation, acquisition outcomes and its evaluation
lifecycle. It must reuse profile, Local Search, Competitor and Reporting
knowledge rather than create another SEO engine. Prospect records, reports and
feedback remain outside shared AI Brain research and tenant business facts.

## Provider capability policy

The implementation stores provider capability results rather than treating
every absent value as a missing field:

- available;
- not set;
- unsupported;
- restricted;
- not confirmed;
- failed.

The preserved profile does not expose a service-list edit flag, so a
service-list change is not proposed even when customer-confirmed services exist.
Search-keyword performance currently returns Google `403` and is marked
restricted. A missing description is a supported, unset field and can be
proposed from customer-confirmed text.

## Audit and plan

`GoogleProfileReadService` reads the selected location and its related profile
capabilities. `PublicBusinessObservationService` is optional and requires
corroborated identity.

The assessment compares provider state, matched public observations and durable
business facts. Findings use explicit states:

- already optimized;
- improvement identified;
- needs confirmation;
- unsupported;
- no action required.

The resulting plan is stored in the existing Business AI Manager growth-plan
version history. A request is opened for only the next highest-priority action,
so customers do not receive several simultaneous questions.

## Consent and execution

Profile execution actions require a specific approval request containing the
exact current and proposed values. GET is read-only; approval uses signed POST,
CSRF and an authorized recipient.

At approval time Greplio:

1. re-reads provider access and location permission;
2. retrieves the current provider value;
3. compares its hash with the proposal's original state;
4. records the approving user and time.

At execution time administrator-triggered code:

1. rechecks connection, pause state, permission and provider capability;
2. revalidates the scalar/structured value and registered action contract;
3. acquires a location execution lock;
4. refreshes the current value and rejects stale proposals;
5. sends only the approved field;
6. reads the profile back;
7. records applied-and-verified or submitted-awaiting-Google-review;
8. treats ambiguous failures as requiring reconciliation rather than retrying.

No automatic reversion of Google changes exists.

## Customer requests and email

The signed request page supports:

- yes / no / not sure;
- confirm / correct structured hours;
- exact proposal approve / request changes.

Transactional email is queued, deduplicated, tracked by recipient, suppressed
during quiet hours, reminded at most once by default, canceled on completion,
and honors a signed email-preference opt-out. No customer messages were sent
during acceptance.

## Retention

Google Business Profile API content is stored only in normalized temporary
snapshots and limited provider facts.

- Snapshot TTL: 24 hours by default.
- Provider API content maximum: 30 calendar days.
- Customer-confirmed facts remain separate and are not treated as Google-owned.
- Disconnect and location removal delete temporary provider observations and
  unresolved proposals.
- Expired historical provider content and stale proposals are purged hourly.

No raw provider payload, credential, token or hidden model reasoning is exposed.

## Safety boundaries

- No public Google modification during Phase 5 acceptance.
- No posts, offers, events, review replies or invitations.
- No rank tracking or competitor intelligence.
- No fabricated category, service, attribute, hours, phone or website.
- No category/identity-sensitive automatic change.
- No unsupported provider field is presented as a missing profile field.
- Phase 5B implementation, public scanning, outreach and report generation have
  not started.
