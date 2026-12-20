# Browser journey

Not executed in this pass. A real authenticated DEV browser journey requires
the permanent QA account credentials and a reachable `dev.greplio.com`, and
must not be faked. The journey remains an external verification gate:

1. Authenticate at `https://dev.greplio.com/login` with `tomtoe6600@gmail.com`.
2. Open the NeoQRcode dashboard and navigate Profile Growth Plan, Review Center, Review Growth, Content Manager, Profile Guard and Weekly Summary.
3. Verify desktop/mobile layouts and reload persistence.
4. Capture sanitized screenshots and application HTML.

Until then, the automated feature tests in `test-logs/` are the local functional evidence.
