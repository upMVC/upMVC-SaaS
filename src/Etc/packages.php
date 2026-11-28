<?php

/**
 * Composer package providers for this host app.
 *
 * Floor: SaasServiceProvider (tenancy + Harvest)
 *      + PaymentsServiceProvider (payment_intents + drivers)
 *
 * Host owns only thin domain overrides (e.g. plan checkout → activate tenant plan).
 *
 * @see https://github.com/upMVC/upMVC/blob/main/docs/BUILD_SAAS_APP.md
 */

return [
    \BitsHost\UpmvcSaas\SaasServiceProvider::class,
    \BitsHost\UpmvcPayments\PaymentsServiceProvider::class,
];
