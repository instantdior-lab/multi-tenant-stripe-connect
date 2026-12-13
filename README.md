# Multi-Tenant Stripe Connect Payment Service

A production-ready, Dockerized **multi-tenant payment microservice** built with **Laravel 12 (PHP 8.3)** and **Stripe Connect**, originally engineered and open-sourced by **[Seostech.fr](https://seostech.fr)**.

It acts as a central payment gateway between a **Control Plane (Portal)**, **multiple isolated Tenant applications/sites**, and **Stripe Connect** — handling merchant onboarding, direct connected-account Checkout Sessions (one-time & subscriptions), refunds, fee inspection, and idempotent webhook relaying.

---

## Architecture Overview

```mermaid
flowchart LR
    Portal["Control Plane / Portal"] -->|"POST /api/v1/tenants/provision\n(HMAC: X-SEOS-Signature)"| API["Payments Service\n(Laravel 12 + PostgreSQL + Redis)"]
    Tenant["Tenant Site / App"] -->|"Checkout, Connect, Refunds\n(HMAC: X-Tenant-Key + X-SEOS-Signature)"| API
    API -->|"Connected Account API"| Stripe["Stripe Connect"]
    Stripe -->|"POST /api/v1/webhooks/stripe\n(Stripe-Signature)"| API
    API -->|"Signed Relay\n(X-Portal-Signature)"| Tenant
    API -->|"Status & Health Callbacks\n(X-SEOS-Signature)"| Portal
```

---

## Key Features

- **Multi-Tenant Stripe Connect:** Provision tenants dynamically, create Stripe Express/Standard accounts, generate onboarding & Express dashboard login links, and sync `charges_enabled` / `payouts_enabled` / `details_submitted` status.
- **Checkout & Subscriptions:** Create and confirm Stripe Checkout Sessions (`payment` and `subscription` modes) directly on each tenant's connected Stripe account.
- **Safe Refunds & Fee Lookup:** Cumulative refund ceiling validation (prevents over-refunding), currency matching, idempotency key support, and Stripe balance transaction fee/net/gross inspection.
- **Idempotent Webhook Relay:** Atomic `processed_at` claim on `stripe_events` prevents duplicate processing; failed tenant relays release the claim and return `503` so Stripe retries automatically.
- **HMAC-SHA256 Security & Replay Protection:**
  - Portal and Tenant endpoints verify `X-SEOS-Timestamp` (300s window) and `X-SEOS-Signature` using `hash_equals`.
  - Tenant requests are deduplicated in Redis (`Cache::add`) to block replay attacks.
  - Tenant secrets are stored encrypted at rest (`Crypt::encryptString`) and hashed.
- **Fail-Closed Production Guard:** Refuses to boot in `production` if `APP_KEY` is empty or left as the placeholder value.
- **Containerized Stack:** Ready-to-run Docker Compose setup with API, Redis queue worker, automatic migrations, PostgreSQL 16, Redis 7, and an optional Cloudflare Tunnel profile.

---

## Quick Start (Docker Compose)

### 1. Configure Environment

```bash
cp .env.payments.example .env.payments
```

Edit `.env.payments` and set at minimum:
- `POSTGRES_PASSWORD` & `REDIS_PASSWORD`
- `APP_KEY` — generate a real Laravel key:
  ```bash
  docker run --rm php:8.3-cli-alpine php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
  ```
- `STRIPE_SECRET_KEY` (`sk_test_...` or `sk_live_...`)
- `STRIPE_CONNECT_WEBHOOK_SECRET` (`whsec_...`)
- `PORTAL_CALLBACK_SECRET` (shared HMAC secret between your control plane and this service)

### 2. Start the Stack

```bash
docker compose -f docker-compose.payments.yml up -d --build
```

The API will be available on `http://localhost:8080` (configurable via `APP_PORT`).

Verify health:

```bash
curl http://localhost:8080/health
```

### Optional: Cloudflare Tunnel

If you want to expose the service via Cloudflare Tunnel without opening public ports:

1. Set `CLOUDFLARE_TUNNEL_TOKEN` in `.env.payments`.
2. Start with the `tunnel` profile:
   ```bash
   docker compose -f docker-compose.payments.yml --profile tunnel up -d
   ```

---

## API Reference

All `api/v1/*` endpoints return JSON.

### Public & Redirect Endpoints

| Method | Path | Description |
| --- | --- | --- |
| `GET` | `/up` | Laravel built-in health check |
| `GET` | `/health` | Checks PostgreSQL & Redis connectivity (`200` ok / `503` degraded) |
| `GET` | `/connect/return` | Stripe Connect onboarding return URL (verifies HMAC `state`, syncs status, redirects) |
| `GET` | `/connect/refresh` | Stripe Connect onboarding refresh URL (generates a fresh onboarding link) |
| `POST` | `/api/v1/webhooks/stripe` | Stripe Connect webhook receiver (verifies `Stripe-Signature`) |

### Portal Endpoints (`portal.signed` middleware)

| Method | Path | Description |
| --- | --- | --- |
| `POST` | `/api/v1/tenants/provision` | Create or update a tenant (`portal_customer_site_id`, `domain`, `tenant_key`, `tenant_secret`, `relay_url`, `portal_callback_url`) |

### Tenant Endpoints (`tenant.signed` middleware)

| Method | Path | Description |
| --- | --- | --- |
| `POST` | `/api/v1/connect/start` (alias: `/api/v1/tenant/connect/start`) | Generate Stripe Connect onboarding URL |
| `POST` | `/api/v1/connect/status` (alias: `/api/v1/tenant/connect/status`) | Sync and return tenant's Stripe Connect account status |
| `POST` | `/api/v1/connect/dashboard` (alias: `/api/v1/tenant/connect/dashboard`) | Generate Stripe Express dashboard login link |
| `POST` | `/api/v1/checkout/create` (alias: `/api/v1/tenant/checkout/create`) | Create a Stripe Checkout Session (`payment` or `subscription`) |
| `POST` | `/api/v1/checkout/confirm` (alias: `/api/v1/tenant/checkout/confirm`) | Retrieve a Checkout Session and trigger tenant relay |
| `POST` | `/api/v1/tenant/payments/fee` | Fetch Stripe fee, net, and gross amounts for a session |
| `POST` | `/api/v1/tenant/refunds/create` | Create a partial or full refund with idempotency key & cumulative cap check |

---

## Request Signing (HMAC-SHA256)

### 1. Portal & Tenant Requests

Both `portal.signed` and `tenant.signed` verify the signature over `"{timestamp}.{rawJsonBody}"`:

```php
$timestamp = (string) time();
$body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
```

Send the following headers:
- **Portal requests:** `X-SEOS-Timestamp`, `X-SEOS-Signature` (signed with `PORTAL_CALLBACK_SECRET`)
- **Tenant requests:** `X-Tenant-Key`, `X-SEOS-Timestamp`, `X-SEOS-Signature` (signed with the tenant's `tenant_secret`)

> **Note:** Timestamps older or newer than **300 seconds** are rejected with `401`. Replayed tenant signatures within 360 seconds are rejected with `409`.

### 2. Outbound Webhook Relay to Tenants

When Stripe sends `checkout.session.completed`, `customer.subscription.*`, or `invoice.paid` / `invoice.payment_failed`, the service relays a normalized JSON payload to the tenant's `relay_url` with:

- Header: `X-Portal-Signature: hash_hmac('sha256', $rawJsonBody, $tenantSecret)`

---

## Project Structure

```text
├── .env.payments.example          # Environment template
├── docker-compose.payments.yml    # API, Worker, Migrate, Postgres, Redis, optional Tunnel
├── LICENSE                        # MIT License
└── api/                           # Laravel 12 application
    ├── app/Http/Controllers/      # Provisioning, Connect, Checkout, Refunds, Webhooks, Health
    ├── app/Http/Middleware/       # VerifyPortalSignature, VerifyTenantSignature
    ├── app/Models/                # Tenant, PaymentSession, StripeEvent, RelayEvent
    ├── app/Services/              # CheckoutService, StripeConnectService, TenantRelayService, PortalCallbackService
    ├── config/                    # Laravel & Stripe/Portal configuration
    └── database/migrations/       # PostgreSQL schema migrations
```

---

## About Seostech.fr

This infrastructure was designed, built, and battle-tested in production by **[Seostech.fr](https://seostech.fr)** to power multi-tenant SaaS & e-commerce payments on top of Stripe Connect.

If you find this project useful, feel free to star the repository, open issues, or submit pull requests!

## License

Licensed under the [MIT License](LICENSE).
