# 02 — Architecture

## Three pieces (+ optional fourth)

```text
bitshost/upmvc                 kernel / runtime
bitshost/upmvc-saas-pack       SaaS modules + Harvest libraries + migrations 001/002
bitshost/upmvc-payments-pack   payment_intents + drivers (required floor)
upMVC-SaaS (this repo)         thin host — PlanBilling + your domains
```

## Request flow

```text
HTTP
  → public/index.php          (defines UPMVC_APP_ROOT)
  → vendor/.../upmvc/src/Etc/Start.php
  → src/Etc/packages.php
  → SaasServiceProvider + PaymentsServiceProvider
  → Router + middleware
  → pack or host module controller
```

## Module loading

```text
vendor/bitshost/upmvc-saas-pack/src/Modules      (first)
vendor/bitshost/upmvc-payments-pack/src/Modules  (with other pack paths)
src/Modules                                      (last — can override pack routes)
```

Domain APIs belong under **`src/Modules/Api/Modules/{Domain}/`** (literal `Modules` segment). Shallower trees are not discovered.

## What the SaaS pack provides

**APIs / shells:** Auth, Plans, Tenants, Admin, PlatformAdmin, TenantApp, TenantShop, Home, …  
**Harvest:** `MailGateway`, `SecretBox`, `Notify*`, `AuditLog`, `Totp`, Attention, i18n overlays — see [Harvest ops](https://github.com/upMVC/upMVC-SaaS-Pack/blob/master/docs/09-harvest-ops.md).  
**Migrations:** `001_saas_layer` (plans/tenants/refresh_tokens), `002_saas_ops_layer` (ops tables).

## Middleware

| Key | Source | Role |
|-----|--------|------|
| `cors` | upMVC | CORS / preflight |
| `jwt` | upMVC | Bearer → `$GLOBALS['current_user']` |
| `tenant` | saas-pack | tenant context |
| `feature:x` | saas-pack | plan feature flag |

## Database

Preferred:

```bash
php vendor/bitshost/upmvc/src/Tools/migrate.php
```

Order: kernel → pack → app. Optional demo shortcut: `database/demo.sql`. Pack seed: `vendor/bitshost/upmvc-saas-pack/database/seed.sql`.

## Payments

Payments pack is a **Composer require** in this starter (`PaymentsServiceProvider` always registered).

| Layer | Owns |
|-------|------|
| payments-pack | `/api/payments*`, drivers (`manual`/`cash`/`bank_transfer`/`stripe`/…), `payment_intents` table |
| host `PlanBilling` | plan price → create intent via pack → activate `tenants.plan_id` (`/api/billing/checkout\|fulfill\|webhook`) |

Default driver: `PAYMENTS_DRIVER=manual`. For Stripe: `composer require stripe/stripe-php` + `PAYMENTS_DRIVER=stripe`.

## Helper CLI

```bash
php vendor/bitshost/upmvc-saas-pack/bin/saas-next.php doctor
```

Discovers packs via each package’s `saas-kit.json`.
