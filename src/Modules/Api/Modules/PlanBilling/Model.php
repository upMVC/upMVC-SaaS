<?php

namespace App\Modules\Api\Modules\PlanBilling;

use App\Common\Bmvc\BaseModel;
use PDO;

/**
 * Host-only plan ↔ tenant persistence. Payment rows live in payments-pack.
 */
class Model extends BaseModel
{
    public function findPlan(int $planId): array|false
    {
        $stmt = $this->conn->prepare(
            'SELECT id, name, price FROM plans WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $planId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function findTenant(int $tenantId): array|false
    {
        $stmt = $this->conn->prepare(
            'SELECT id, slug, plan_id, status FROM tenants WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $tenantId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** Platform-admin lookup (no tenant scope). */
    public function findPaymentById(int $paymentId): array|false
    {
        $stmt = $this->conn->prepare(
            'SELECT * FROM payment_intents WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $paymentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Set plan_id only — never force status=active over an admin suspension.
     * Caller must refuse suspended tenants before calling this.
     */
    public function activatePlan(int $tenantId, int $planId): bool
    {
        $stmt = $this->conn->prepare(
            "UPDATE tenants
             SET plan_id = :plan,
                 status = IF(status = 'suspended', status, 'active')
             WHERE id = :tenant"
        );
        return $stmt->execute([':plan' => $planId, ':tenant' => $tenantId]);
    }

    public function findPaymentByProviderRef(string $providerRef): array|false
    {
        $stmt = $this->conn->prepare(
            'SELECT * FROM payment_intents WHERE provider_ref = :ref LIMIT 1'
        );
        $stmt->execute([':ref' => $providerRef]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Idempotent consume of a succeeded plan payment (same connection / optional txn).
     */
    public function tryFulfillPlanPayment(int $tenantId, int $paymentId): bool
    {
        $ts = gmdate('c');
        $stmt = $this->conn->prepare(
            "UPDATE payment_intents
             SET metadata_json = JSON_SET(
                    COALESCE(NULLIF(metadata_json, ''), JSON_OBJECT()),
                    '$.plan_fulfilled_at',
                    :ts
                 ),
                 updated_at = NOW()
             WHERE id = :id
               AND tenant_id = :tid
               AND status = 'succeeded'
               AND (
                    NULLIF(metadata_json, '') IS NULL
                    OR JSON_EXTRACT(metadata_json, '$.plan_fulfilled_at') IS NULL
               )"
        );
        $stmt->execute([
            ':ts'  => $ts,
            ':id'  => $paymentId,
            ':tid' => $tenantId,
        ]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Atomic fulfill + activate on one PDO connection.
     *
     * @return array{ok:bool, reason?:string}
     */
    public function fulfillAndActivate(int $tenantId, int $paymentId, int $planId): array
    {
        try {
            $this->conn->beginTransaction();
            if (!$this->tryFulfillPlanPayment($tenantId, $paymentId)) {
                $this->conn->rollBack();
                return ['ok' => false, 'reason' => 'already_fulfilled'];
            }
            if (!$this->activatePlan($tenantId, $planId)) {
                $this->conn->rollBack();
                return ['ok' => false, 'reason' => 'activate_failed'];
            }
            $this->conn->commit();
            return ['ok' => true];
        } catch (\Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log('PlanBilling fulfillAndActivate: ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'transaction_failed'];
        }
    }

    public function markPaymentSucceeded(int $tenantId, int $paymentId, ?string $providerRef = null): bool
    {
        $stmt = $this->conn->prepare(
            'UPDATE payment_intents
             SET status = \'succeeded\',
                 provider_ref = COALESCE(:pref, provider_ref),
                 updated_at = NOW()
             WHERE id = :id AND tenant_id = :tid'
        );
        $stmt->execute([
            ':pref' => $providerRef,
            ':id'   => $paymentId,
            ':tid'  => $tenantId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function isPlanPaymentFulfilled(array $row): bool
    {
        $meta = $row['metadata_json'] ?? null;
        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($meta)) {
            return false;
        }
        return isset($meta['plan_fulfilled_at']) && (string) $meta['plan_fulfilled_at'] !== '';
    }
}
