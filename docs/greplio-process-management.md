# Greplio Process Management

Greplio production and staging need two separate process managers:

- `systemd` or Supervisor owns the long-running Horizon process: `php artisan horizon`.
- cron or a `systemd` timer runs `php artisan schedule:run` every minute.
- Laravel scheduler dispatches due lightweight selector commands.
- Horizon processes queued jobs on `default`, `dataforseo`, and `seo`.
- Horizon is not started by the Laravel scheduler.

## Horizon Service

Example `systemd` unit: `/etc/systemd/system/greplio-horizon.service`.

```ini
[Unit]
Description=Greplio Laravel Horizon
After=network.target redis-server.service

[Service]
Type=simple
WorkingDirectory=/root/project/greplio
ExecStart=/usr/bin/php artisan horizon
Restart=always
RestartSec=5
TimeoutStopSec=3600
StandardOutput=append:/root/project/greplio/storage/logs/horizon-systemd.log
StandardError=append:/root/project/greplio/storage/logs/horizon-systemd.log

[Install]
WantedBy=multi-user.target
```

The production user may differ from `root`; set `User=` and file permissions to match the deployed host. Journald-only logging is also acceptable if log retention is configured.

## Horizon Commands

```bash
sudo systemctl daemon-reload
sudo systemctl enable greplio-horizon
sudo systemctl start greplio-horizon
sudo systemctl status greplio-horizon --no-pager
journalctl -u greplio-horizon -f
php artisan horizon:status
php artisan horizon:terminate
sudo systemctl restart greplio-horizon
```

Use `/horizon` in a browser as an authenticated admin to inspect queues, failures, and retries.

## Deploy Flow

```bash
cd /root/project/greplio
git pull
composer install --no-dev --optimize-autoloader
npm run build
php artisan migrate --force
php artisan app:export-configs
php artisan optimize:clear
php artisan horizon:terminate
```

After `horizon:terminate`, the supervised process restarts Horizon with fresh code. Do not manually run `php artisan horizon` in an SSH session when `systemd` or Supervisor owns Horizon.

## Scheduler Setup

Option A: cron.

```cron
* * * * * cd /root/project/greplio && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Option B: a `systemd` timer that runs the same command every minute.

Use either cron or a timer, not both. Duplicate scheduler triggers can submit duplicate selector work even when individual commands use overlap protection.

## Health Checks

```bash
php artisan horizon:status
php artisan schedule:list
php artisan greplio:failed-jobs-audit --include-seo-data
php artisan queue:failed
php artisan greplio:staging-smoke-test --json
```

Also check `/horizon` in the browser as an admin user.

## Troubleshooting

- Horizon inactive: check `sudo systemctl status greplio-horizon --no-pager`, `journalctl -u greplio-horizon -f`, Redis availability, PHP path, and log write permissions.
- Duplicate Horizon processes: keep one owner only; stop manual SSH `php artisan horizon` sessions if `systemd` owns the service.
- Failed jobs increasing: inspect `/horizon`, run `php artisan queue:failed`, and run `php artisan greplio:failed-jobs-audit --include-seo-data`.
- `dataforseo` or `seo` queues not processing: confirm Horizon watches `default`, `dataforseo`, and `seo`, then run `php artisan horizon:status`.
- Scheduler not firing: confirm the cron entry or timer is active and `php artisan schedule:list` shows due Greplio commands.
- cron and timer both active: disable one scheduler trigger path.
- Redis unavailable: Horizon cannot process Redis queues until Redis is healthy.
- Permissions or log write issues: ensure the service user can read the app and write `storage/` and `bootstrap/cache/`.
- Stale code after deploy: run `php artisan horizon:terminate` so the supervised Horizon process restarts with the current release.
