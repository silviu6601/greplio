# Known limitations

## Confirmed application / verification gaps

- Live Google Business Profile writes remain disabled and unverified. The R3
  service-list execution was performed only in the isolated simulated profile;
  no real Google data changed.
- Real DEV backend revision parity is not proven by this run. The DEV browser
  session confirms the connected NeoQRcode profile page renders, but the served
  backend commit was not independently read from the deployment.
- The simulated Water Heater Repair demand figure used by the QA fixture is a
  synthetic fixture value, not a fresh keyword-volume measurement.

## Missing evidence

- No authorized live Google write or independent provider read-back was
  performed, so `applied_verified` against the real provider remains unverified.
- No observed human business owner session was performed; the DEV and local
  journeys were operated by an automated browser.

## External provider blockers

- A real Google service-list update requires separate owner authorization of
  the exact test location, operation and payload. Existing DEV credentials do
  not authorize arbitrary mutations.

## Minor improvements (backlogged)

- Tighten `TRUSTED_PROXIES` from `'*'` to the actual Cloudflare ranges.
- Reconcile dashboard `BusinessAssessment` state with profile `ProfileAudit`
  state.
