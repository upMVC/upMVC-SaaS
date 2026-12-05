# Agent context — composed upMVC SaaS host

This app uses **Composer libraries**, not a forked kernel:

- `bitshost/upmvc` — kernel
- `bitshost/upmvc-saas-pack` — tenancy + Harvest
- `bitshost/upmvc-payments-pack` — payment intents + drivers (required floor in this starter)
- optional later (opt-in via Composer `suggest`, not required by default): `bitshost/upmvc-jobs-pack` (DB queue/cron), `bitshost/upmvc-files-pack` (private uploads + signed downloads), `bitshost/upmvc-psr-bridge` (PSR-7/15/17), or other packs with `saas-kit.json`

## Before coding

```bash
php vendor/bitshost/upmvc-saas-pack/bin/saas-next.php doctor
php vendor/bitshost/upmvc-saas-pack/bin/saas-next.php agent --goal "…"
```

Paste `docs/agent/generated/saas-last-prompt.md` into the chat when generated.

Human setup guide (kernel repo): [BUILD_SAAS_APP.md](https://github.com/upMVC/upMVC/blob/main/docs/BUILD_SAAS_APP.md).

## Must

1. Scope tenant data with `tenant_id`
2. Domain modules under `src/Modules/Api/Modules/{Domain}/` (literal `Modules` segment)
3. Prefer pack libraries (`MailGateway`, `NotifyRegistry`, `SecretBox`, `Totp`, `AuditLog`, …) — do not copy them into the app
4. Register product notify types in a host provider — pack registry stays empty of domain keys
5. Payment intents / drivers stay in payments-pack; host `PlanBilling` only maps plan price → pack charge → activate `tenants.plan_id`

## Never

- Commit `.env`, vault secrets, or live payment keys
- Put vertical-only logic into saas-pack / payments-pack
- Re-introduce a host Stripe Checkout module that bypasses the payments pack
- Invent prices or payment flows that belong in a pack library
