---
name: greplio-real-test
description: Mandatory before saying any Greplio work is complete, done, fixed or working. Test it for real with Playwright on https://dev.greplio.com/dashboard.
---

# Real test before "complete"

Permanent owner rule, 29 December 2026.

**Never say work is complete, done, fixed or working until it has passed a real Playwright test.**
Unit tests, HTTP 200, source reading and builds do not count on their own.

## Steps

1. Load the DEV login from the gitignored `.env.playwright` (`DEV_BASE_URL`, `DEV_EMAIL`,
   `DEV_PASSWORD`). Never print, commit or copy these values anywhere. Never change the password.
2. Sign in through `/login` with Playwright, then open `https://dev.greplio.com/dashboard`.
3. Exercise the changed journey with real clicks through normal navigation, then reload and check
   that the result persisted. Cover one negative or empty case.
4. Check 1440 and 390 px (also 320 and 768 for layout changes): no sideways scroll, no console or
   page errors, no failed requests.
5. Take screenshots and look at them.
6. Report what was exercised, what was observed and what was not tested.

If the test cannot run or fails, say **not complete**, with the reason. Do not substitute local
results for DEV.

Do not publish to Google, send messages, make charges or start paid provider runs while testing
without separate approval.
