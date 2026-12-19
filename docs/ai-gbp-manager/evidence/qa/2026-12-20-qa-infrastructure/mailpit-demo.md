# Mailpit isolated email demonstration

Mailpit 1.35.1 was started on `127.0.0.1:1026` (SMTP) and `127.0.0.1:8026`
(HTTP/API) to avoid the already-running Docker Mailpit on 1025/8025.

Command used for the isolated send (no real customers):

```bash
MAIL_MAILER=smtp MAIL_HOST=127.0.0.1 MAIL_PORT=1026 MAIL_ENCRYPTION= \
MAIL_FROM_ADDRESS=qa@greplio.test MAIL_FROM_NAME='Greplio QA' \
php artisan tinker --execute 'Mail::raw("QA infrastructure test email body", fn ($m) => $m->to("qa@greplio.test")->subject("Greplio QA mail test"));'
```

Verified through Mailpit's API:

- `GET /api/v1/messages` returned total `1`.
- Subject: `Greplio QA mail test`.
- From: `qa@greplio.test`.
- To: `qa@greplio.test`.
- Body snippet: `QA infrastructure test email body`.

Email links, confirmation actions and expiry rejection are covered by the
application's normal Laravel signed-route tests; they were not exercised in
this isolated smoke because no product mail flow was changed.
