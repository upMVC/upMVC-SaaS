<?php

namespace App\Modules\Api\Modules\PlanBilling;

use App\Etc\Config\Environment;
use BitsHost\UpmvcPayments\Gateway\GatewayResolver;
use BitsHost\UpmvcPayments\Gateway\StripeGateway;
use BitsHost\UpmvcPayments\PaymentRecord;
use BitsHost\UpmvcSaas\Http\SaasApiController;

/**
 * Thin host bridge: plan price → payments-pack charge → activate tenants.plan_id.
 *
 * - checkout: tenant_owner (tenant JWT)
 * - fulfill:  platform_admin only (offline OP/cash confirmation — never the payer)
 * - webhook:  Stripe HMAC → activate once
 */
class Controller extends SaasApiController
{
    private function currency(): string
    {
        $c = strtoupper(trim((string) (
            Environment::get('PAYMENTS_CURRENCY')
            ?: getenv('PAYMENTS_CURRENCY')
            ?: ($_ENV['PAYMENTS_CURRENCY'] ?? 'EUR')
        )));
        return preg_match('/^[A-Z]{3}$/', $c) ? $c : 'EUR';
    }

    /** Drivers the host may use for plan checkout (never arbitrary client override). */
    private function allowedDrivers(): array
    {
        $raw = (string) (
            Environment::get('BILLING_ALLOWED_DRIVERS')
            ?: getenv('BILLING_ALLOWED_DRIVERS')
            ?: ($_ENV['BILLING_ALLOWED_DRIVERS'] ?? '')
        );
        $raw = trim($raw);
        if ($raw === '') {
            $fallback = (string) (
                Environment::get('PAYMENTS_DRIVER')
                ?: getenv('PAYMENTS_DRIVER')
                ?: ($_ENV['PAYMENTS_DRIVER'] ?? 'manual')
            );
            $raw = $fallback !== '' ? $fallback : 'manual';
        }
        $list = array_values(array_filter(array_map(
            static fn(string $d): string => strtolower(trim($d)),
            explode(',', $raw)
        )));
        return $list !== [] ? $list : ['manual'];
    }

    private function resolveCheckoutDriver(?string $requested): string
    {
        $allowed = $this->allowedDrivers();
        if ($requested === null || trim($requested) === '') {
            return $allowed[0];
        }
        $name = strtolower(trim($requested));
        if (!in_array($name, $allowed, true)) {
            $this->error('Driver not allowed for plan billing', 422);
        }
        return $name;
    }

    private function requireRole(string ...$roles): void
    {
        $role = (string) ($this->user['role'] ?? '');
        if (!in_array($role, $roles, true)) {
            $this->error('Forbidden', 403);
        }
    }

    /**
     * POST /api/billing/checkout  ['cors','jwt']
     * Body: { "plan_id": 2 }  — optional "driver" only if in BILLING_ALLOWED_DRIVERS
     */
    public function checkout(): never
    {
        $this->requireRole('tenant_owner');

        $body     = $this->requireFields(['plan_id']);
        $tenantId = (int) ($this->user['tenant_id'] ?? 0);

        if ($tenantId < 1) {
            $this->error('No tenant in token', 403);
        }

        $model  = new Model();
        $tenant = $model->findTenant($tenantId);
        if ($tenant === false) {
            $this->error('Unknown tenant', 404);
        }
        if (($tenant['status'] ?? '') === 'suspended') {
            $this->error('Tenant is suspended', 403);
        }

        $planId = (int) $body['plan_id'];
        $plan   = $model->findPlan($planId);
        if (!$plan) {
            $this->error('Plan not found', 404);
        }

        $amountCents = (int) round((float) $plan['price'] * 100);
        $meta        = [
            'purpose' => 'plan_subscribe',
            'plan_id' => (string) $planId,
        ];

        if ($amountCents < 1) {
            // Free plan: no payment row — still owner-only + not suspended
            if (!$model->activatePlan($tenantId, $planId)) {
                $this->error('Could not activate plan', 500);
            }
            $this->success([
                'activated' => true,
                'plan_id'   => $planId,
                'tenant'    => $model->findTenant($tenantId),
            ], 'Free plan activated');
        }

        $driverName = $this->resolveCheckoutDriver(
            isset($body['driver']) ? (string) $body['driver'] : null
        );
        $currency = $this->currency();

        try {
            $gateway = GatewayResolver::driver($driverName);
            $result  = $gateway->createPayment([
                'tenant_id'    => $tenantId,
                'amount_cents' => $amountCents,
                'currency'     => $currency,
                'description'  => 'Plan ' . (string) $plan['name'],
                'metadata'     => $meta,
            ]);
        } catch (\Throwable $e) {
            error_log('PlanBilling checkout driver error: ' . $e->getMessage());
            $this->error('Payment gateway unavailable', 503);
        }

        $paymentId = PaymentRecord::create([
            'tenant_id'    => $tenantId,
            'amount_cents' => $amountCents,
            'currency'     => $currency,
            'driver'       => $gateway->name(),
            'status'       => (string) ($result['status'] ?? 'pending'),
            'provider_ref' => $result['provider_ref'] ?? null,
            'description'  => 'Plan ' . (string) $plan['name'],
            'metadata'     => $meta,
        ]);

        $out = [
            'payment_id'    => $paymentId,
            'plan_id'       => $planId,
            'status'        => $result['status'] ?? 'pending',
            'driver'        => $gateway->name(),
            'provider_ref'  => $result['provider_ref'] ?? null,
            'client_secret' => $result['client_secret'] ?? null,
            'hint'          => 'Card: confirm client_secret; activation via Stripe webhook. Offline: wait for platform_admin fulfill after funds clear.',
        ];
        $this->mergeSafeBankFields($out, is_array($result['raw'] ?? null) ? $result['raw'] : []);

        $this->success($out, 'Plan payment created');
    }

    /**
     * POST /api/billing/fulfill  ['cors','jwt']
     * Body: { "payment_id": 12 }
     * platform_admin only — confirms offline funds, then activates plan.
     */
    public function fulfill(): never
    {
        $this->requireRole('platform_admin');

        $body      = $this->requireFields(['payment_id']);
        $paymentId = (int) $body['payment_id'];
        $model     = new Model();
        $row       = $model->findPaymentById($paymentId);
        if ($row === false) {
            $this->error('Payment not found', 404);
        }

        $tenantId = (int) ($row['tenant_id'] ?? 0);
        if ($tenantId < 1) {
            $this->error('Payment missing tenant', 422);
        }

        $tenant = $model->findTenant($tenantId);
        if ($tenant === false) {
            $this->error('Unknown tenant', 404);
        }
        if (($tenant['status'] ?? '') === 'suspended') {
            $this->error('Tenant is suspended', 403);
        }

        if ($model->isPlanPaymentFulfilled($row)) {
            $this->error('Payment already fulfilled', 409);
        }

        if (($row['status'] ?? '') !== 'succeeded') {
            $this->error('Payment not marked succeeded yet (platform must confirm offline funds first)', 409);
        }

        $meta   = $this->decodeMeta($row['metadata_json'] ?? null);
        $planId = (int) ($meta['plan_id'] ?? 0);
        if ($planId < 1 || ($meta['purpose'] ?? '') !== 'plan_subscribe') {
            $this->error('Payment is not a plan subscription', 422);
        }

        $plan = $model->findPlan($planId);
        if (!$plan) {
            $this->error('Plan not found', 404);
        }

        $match = $this->paymentMatchesPlan($row, $plan);
        if ($match !== null) {
            $this->error($match, 422);
        }

        $done = $model->fulfillAndActivate($tenantId, $paymentId, $planId);
        if (!($done['ok'] ?? false)) {
            $reason = (string) ($done['reason'] ?? 'failed');
            if ($reason === 'already_fulfilled') {
                $this->error('Payment already fulfilled', 409);
            }
            $this->error('Could not activate plan', 500);
        }

        $this->success([
            'activated'  => true,
            'plan_id'    => $planId,
            'payment_id' => $paymentId,
            'tenant_id'  => $tenantId,
            'tenant'     => $model->findTenant($tenantId),
        ], 'Plan activated');
    }

    /**
     * POST /api/billing/webhook — Stripe HMAC only.
     * After valid signature: business terminal states return 200 (no 72h retry loop).
     */
    public function webhook(): never
    {
        $payload = file_get_contents('php://input') ?: '';
        $headers = [];
        if (isset($_SERVER['HTTP_STRIPE_SIGNATURE'])) {
            $headers['Stripe-Signature'] = (string) $_SERVER['HTTP_STRIPE_SIGNATURE'];
        }

        try {
            $parsed = (new StripeGateway())->parseWebhook($payload, $headers);
        } catch (\Throwable $e) {
            error_log('PlanBilling webhook error: ' . $e->getMessage());
            $this->error('Invalid webhook signature', 400);
        }

        $event = (string) ($parsed['event'] ?? '');
        $ref   = (string) ($parsed['provider_ref'] ?? '');
        if ($ref === '') {
            $this->success(['ignored' => $event, 'reason' => 'no provider_ref']);
        }

        $okEvent = $event === 'payment_intent.succeeded'
            || (($parsed['status'] ?? '') === 'succeeded' && str_starts_with($event, 'payment_intent.'));
        if (!$okEvent) {
            $this->success(['ignored' => $event]);
        }

        $model = new Model();
        $row   = $model->findPaymentByProviderRef($ref);
        if ($row === false) {
            error_log("PlanBilling webhook: unknown provider_ref={$ref}");
            $this->success(['activated' => false, 'reason' => 'unknown_payment']);
        }

        $tenantId  = (int) $row['tenant_id'];
        $paymentId = (int) $row['id'];

        if ($model->isPlanPaymentFulfilled($row)) {
            $this->success([
                'activated'  => false,
                'reason'     => 'already_fulfilled',
                'payment_id' => $paymentId,
            ]);
        }

        $model->markPaymentSucceeded($tenantId, $paymentId, $ref);

        $meta   = $this->decodeMeta($row['metadata_json'] ?? null);
        $planId = (int) ($meta['plan_id'] ?? 0);
        if ($planId < 1 || ($meta['purpose'] ?? '') !== 'plan_subscribe') {
            $this->success([
                'payment_updated' => true,
                'activated'       => false,
                'reason'          => 'not_plan_subscribe',
            ]);
        }

        $tenant = $model->findTenant($tenantId);
        if ($tenant === false) {
            error_log("PlanBilling webhook: unknown tenant_id={$tenantId} payment_id={$paymentId}");
            $this->success(['activated' => false, 'reason' => 'unknown_tenant', 'payment_id' => $paymentId]);
        }
        if (($tenant['status'] ?? '') === 'suspended') {
            error_log("PlanBilling webhook: tenant suspended id={$tenantId} payment_id={$paymentId} — manual review");
            $this->success(['activated' => false, 'reason' => 'tenant_suspended', 'payment_id' => $paymentId]);
        }

        $plan = $model->findPlan($planId);
        if (!$plan) {
            error_log("PlanBilling webhook: plan missing id={$planId} payment_id={$paymentId}");
            $this->success(['activated' => false, 'reason' => 'plan_not_found', 'payment_id' => $paymentId]);
        }

        $mismatch = $this->paymentMatchesPlan($row, $plan);
        if ($mismatch !== null) {
            error_log("PlanBilling webhook: {$mismatch} payment_id={$paymentId}");
            $this->success(['activated' => false, 'reason' => 'amount_mismatch', 'payment_id' => $paymentId]);
        }

        $done = $model->fulfillAndActivate($tenantId, $paymentId, $planId);
        if (!($done['ok'] ?? false)) {
            $reason = (string) ($done['reason'] ?? 'activate_failed');
            if ($reason === 'already_fulfilled') {
                $this->success([
                    'activated'  => false,
                    'reason'     => 'already_fulfilled',
                    'payment_id' => $paymentId,
                ]);
            }
            // Transient DB errors — 500 so Stripe retries (do not ack as processed)
            error_log("PlanBilling webhook fulfillAndActivate failed: {$reason} payment_id={$paymentId}");
            $this->error('Temporary fulfillment error', 500);
        }

        $this->success([
            'activated'  => true,
            'tenant_id'  => $tenantId,
            'plan_id'    => $planId,
            'payment_id' => $paymentId,
        ], 'Plan activated');
    }

    /**
     * Copy safe bank / instruction fields from gateway raw (top-level or raw.bank).
     *
     * @param array<string,mixed> $out
     * @param array<string,mixed> $raw
     */
    private function mergeSafeBankFields(array &$out, array $raw): void
    {
        $bank = is_array($raw['bank'] ?? null) ? $raw['bank'] : [];
        foreach (['iban', 'bic', 'beneficiary', 'bank_name'] as $k) {
            $v = $bank[$k] ?? $raw[$k] ?? null;
            if (is_scalar($v) && (string) $v !== '') {
                $out[$k] = $v;
            }
        }
        if (isset($raw['instructions']) && is_scalar($raw['instructions'])) {
            $out['instructions'] = $raw['instructions'];
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $plan
     * @return string|null error message or null if OK
     */
    private function paymentMatchesPlan(array $row, array $plan): ?string
    {
        $expected = (int) round((float) $plan['price'] * 100);
        $actual   = (int) ($row['amount_cents'] ?? -1);
        if ($actual !== $expected) {
            return 'Payment amount does not match plan';
        }
        $payCur  = strtoupper((string) ($row['currency'] ?? ''));
        $wantCur = $this->currency();
        if ($payCur !== '' && $payCur !== $wantCur) {
            return 'Payment currency does not match';
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function decodeMeta(mixed $json): array
    {
        if (is_array($json)) {
            return $json;
        }
        if (!is_string($json) || $json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : [];
    }
}
