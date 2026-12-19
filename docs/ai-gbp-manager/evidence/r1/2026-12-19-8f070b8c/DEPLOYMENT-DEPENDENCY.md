# DEV deployment dependency

The current environment can run the application locally and can commit
inspectable evidence to GitHub, but it cannot deploy to `dev.greplio.com`.

## What exists

- `deploy.php` is the SaaSykit Deployer template with placeholder host
  `1.2.3.4`, placeholder repository `git@github.com:username/saasykit.git`
  and placeholder domain `yourdomain.com`. It is not the established Greplio
  deployment mechanism.
- No `.github/workflows` files exist in this repository.
- No DEV host, SSH key, Deployer host config, server credential or deployment
  secret exists in this environment.

## Exact minimum dependency

One of the following is required to restore remote DEV evidence delivery:

- An authorized DEV host for `dev.greplio.com`, plus an SSH deployment user
  and key with permission to deploy the repository, or
- A GitHub Actions workflow with the authorized host and deploy secrets
  stored in repository or environment secrets, or
- Another owner-approved artifact service that can serve signed downloads.

No secrets may be committed to Git. Local validation can continue through
`php artisan serve`; that is how the browser evidence in this folder was
captured.
