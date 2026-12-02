# ProtoKeyLabs Edge Security & Production Operations Runbook

This document captures the infrastructure and edge controls that complement the Laravel application security layer.

## 1. DNS, TLS & Reverse Proxy
- Place both the storefront domain and API subdomain behind Cloudflare (`Proxied` / orange-clouded DNS).
- Set Cloudflare SSL/TLS mode to **Full (strict)** with valid origin certificates on Nginx/Caddy.
- Enable **Always Use HTTPS**, **Minimum TLS Version 1.2** (prefer TLS 1.3), and HSTS (`max-age=31536000; includeSubDomains`).
- Lock origin firewall ingress (`80/443`) to Cloudflare IP ranges plus trusted admin/CI IPs so the origin IP cannot be probed directly.
- Set `TRUSTED_PROXIES` in `.env` to Cloudflare/load-balancer CIDRs so `$request->ip()` reflects `CF-Connecting-IP` / `X-Forwarded-For` accurately for rate limiting.

## 2. WAF & Edge Rate Limiting
- Enable Cloudflare Managed WAF ruleset + OWASP Core Ruleset.
- Configure edge rate-limiting rules as a defense-in-depth layer before PHP-FPM:
  - `/api/auth/login`, `/api/admin/auth/*`: tight burst threshold per IP.
  - `/api/checkout`, `/api/coupons/validate`: moderate per-IP limit with Turnstile challenge fallback.
  - `/api/webhooks/razorpay`: allow Razorpay webhook traffic without interactive JS challenges (signature verified inside `RazorpayWebhookController`).

## 3. Bot Protection (Turnstile + Honeypot)
- **Leaving keys unset (default local/staging)**: When `TURNSTILE_SECRET_KEY` is blank on the backend (and `VITE_TURNSTILE_SITE_KEY` is blank on the frontend), `VerifyTurnstileMiddleware` passes requests through and `TurnstileWidget` renders nothing. Do NOT set `TURNSTILE_SECRET_KEY` without also configuring `VITE_TURNSTILE_SITE_KEY`, or protected forms (`/api/auth/register`, `/api/auth/forgot-password`, `/api/custom-orders`, `/api/contact`) will reject submissions missing `turnstile_token`.
- **Production enforcement**: Set both `TURNSTILE_SECRET_KEY` in backend `.env` and matching `VITE_TURNSTILE_SITE_KEY` in the frontend build env. The frontend renders Cloudflare Turnstile on registration, forgot-password, contact, and custom-order forms and sends `turnstile_token` to the API.
- `VerifyTurnstileMiddleware` verifies `cf-turnstile-response` / `turnstile_token` server-side against `https://challenges.cloudflare.com/turnstile/v0/siteverify`.
- `HoneypotMiddleware` silently neutralizes automated submissions filling `_honey` on `/api/auth/register`, `/api/auth/forgot-password`, `/api/custom-orders`, and `/api/contact`.

## 4. Request Body Limits
- Limit web server `client_max_body_size` to **12M** on `/api/custom-orders` (supports up to 4 reference images at 2 MB each + multipart overhead) and **2M** on general JSON API endpoints.

## 5. Edge Caching Policy
- Public storefront catalog endpoints (`/api/home`, `/api/products`, `/api/products/{slug}`, `/api/series`, `/api/categories`) may be cached briefly at the CDN (`Cache-Control: public, max-age=60, s-maxage=300, stale-while-revalidate=600`).
- Authenticated and personal endpoints (`/api/account/*`, `/api/admin/*`, `/api/auth/*`, `/api/orders/guest/*`, `/api/checkout*`) emit `Cache-Control: private, no-store` and MUST have a Cloudflare Cache Rule bypassing cache completely.
- Static hashed Vite assets (`/assets/*`) and self-hosted fonts (`/fonts/*`) use `Cache-Control: public, max-age=31536000, immutable`.

## 6. Background Queues & Automated Backups
- Set `QUEUE_CONNECTION=redis` in production and supervise `php artisan queue:work --sleep=3 --tries=3 --max-time=3600` using systemd or Supervisor so confirmation emails, contact alerts, and view counters never block HTTP responses.
- Enable daily automated encrypted MySQL backups (`mysqldump --single-transaction | gzip | gpg/age`) synced off-host, plus periodic restore drills and disk/alert monitoring.
