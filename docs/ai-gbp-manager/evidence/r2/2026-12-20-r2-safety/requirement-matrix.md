# R2 safety gate requirement-to-evidence matrix

Status: VERIFIED (implementer observed), PARTIALLY VERIFIED, BLOCKED. Independent
acceptance remains with ChatGPT and the project owner.

| ID | Requirement | Observed result | Evidence | Status |
| --- | --- | --- | --- | --- |
| R2-G1 | Budget activation uses trusted deployment configuration only, never Host/forwarded headers | `TestingSpend::active()` reads `GREPLIO_DEPLOYMENT_TIER`; production tier stays inactive even with `Host: dev.greplio.com` + `X-Forwarded-Host` | `app/Services/TestingSpend.php`, `config/profile_audit.php`, `tests/Feature/TestingSpendEnvironmentTest.php` | VERIFIED |
| R2-G2 | Reset command refuses production or genuine customer data | Command requires development tier plus `simulated-team-` QA identity before deletion; 3 guard tests pass | `app/Console/Commands/ResetR2SimulatedLocation.php`, `SimulateR2ProviderChange.php`, `tests/Feature/R2SimulatedCommandsGuardTest.php` | VERIFIED |
| R2-G3 | No contradictory Ready/Prepared/Approved/Published states | At-a-glance summary is lifecycle-derived; ready state says "Nothing has been prepared yet" | `app/Filament/Dashboard/Pages/ProfileOptimization.php`, `profile-optimization.blade.php`, `html/01..06` | VERIFIED |
| R2-G4 | Repeated content preparation cannot create duplicate drafts or paid AI calls | Topic shows "Draft saved"; repeated generation returns same item with one AI call | `app/Services/ContentManager/ContentManagerService.php`, `content-manager.blade.php`, `ContentManagerServiceTest` (2 new tests), `html/07` | VERIFIED |
| R2-G5 | Complete stale-proposal recovery through the real browser | prepare → AC Repair provider change → stale rejection → regenerate → approve → reload persistence; proposed services exactly `[Drain Cleaning, Emergency Plumbing, AC Repair, Water Heater Repair]` | `html/01..06`, `state/stale-recovery-final-state.json` | VERIFIED |
| R2-G6 | Real DEV desktop and mobile with connected NeoQRcode | Desktop + fresh 390px captures; sidebar closed; completed review visible; DEV theme asset matches local tested build | `html/10..13`, `state/dev-application-identity.json` | PARTIALLY VERIFIED (visual judgment pending) |
| R2-G7 | R3 provider capability matrix from official docs and actual adapters | Matrix maps bundle.social, DataForSEO and AI providers to adapter methods and status | `docs/ai-gbp-manager/R3-PROVIDER-CAPABILITY-MATRIX.md` | VERIFIED |
