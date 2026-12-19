# Greplio QA commands

Run from the repository root. Credentials come from the gitignored `.env.playwright`.

| Command | Purpose |
| --- | --- |
| `npm run qa:doctor` | Show installed tools, versions, app reachability, skills and missing dependencies |
| `npm run qa:smoke` | Fast desktop smoke: public page, authenticated profile, persistence |
| `npm run qa:e2e` | Smoke across all configured Chromium viewport projects |
| `npm run qa:mobile` | Smoke at 390px, 320px and 768px |
| `npm run qa:visual` | Visual regression against committed baselines (desktop + mobile) |
| `npm run qa:visual:update` | Regenerate baselines; review the diff before committing |
| `npm run qa:accessibility` | axe-core scan on public and authenticated pages |
| `npm run qa:review` | Index screenshots into a structured visual-review file |
| `npm run qa:evidence` | Validate the historical R2 evidence folder |
| `npm run qa:verify` | Validate an evidence folder (defaults to the R2 benchmark) |
| `npm run qa:acceptance` | Desktop + mobile smoke and accessibility with video/trace on |
| `npm run qa:full` | Doctor + smoke + accessibility + evidence validation |

## Local app server

```bash
APP_URL=http://127.0.0.1:8010 SESSION_SECURE_COOKIE=false php artisan serve --host=127.0.0.1 --port=8010
```

## Acceptance mode

`QA_ACCEPTANCE=1` enables video, trace and screenshot recording for every test. Keep the
resulting artifacts private; traces and auth state can contain sensitive data.

## Failure rules

- Critical unexpected failures produce a failing exit code.
- Missing mandatory routes are recorded as blocked or failed, never silently skipped.
- Never weaken an assertion or delete evidence to make a failing check pass.
