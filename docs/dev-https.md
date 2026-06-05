# Greplio Dev HTTPS

Public dev/staging traffic for Greplio should be browser-facing only at:

```text
https://dev.greplio.com
```

Cloudflare handles browser HTTPS. Nginx is the public HTTP entry on the Ubuntu server and proxies to Laravel on:

```text
http://127.0.0.1:8000
```

The Laravel environment for this setup must use:

```env
APP_URL=https://dev.greplio.com
ASSET_URL=https://dev.greplio.com
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=*
FORCE_HTTPS=true
```

Required Nginx proxy headers:

```nginx
proxy_set_header Host $host;
proxy_set_header X-Real-IP $remote_addr;
proxy_set_header CF-Connecting-IP $http_cf_connecting_ip;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Host $host;
proxy_set_header X-Forwarded-Proto https;
proxy_set_header X-Forwarded-Port 443;
proxy_set_header X-Forwarded-Ssl on;
```

For public `dev.greplio.com`, use built Vite assets and keep `public/hot` absent:

```bash
php artisan greplio:fix-dev-assets
npm run build
php artisan optimize:clear
php artisan config:clear
php artisan view:clear
php artisan greplio:doctor-https
```

Use `npm run dev` only for local browser development, or with a Vite/HMR URL that is public and HTTPS-safe for the browser. Do not commit `public/hot`.
