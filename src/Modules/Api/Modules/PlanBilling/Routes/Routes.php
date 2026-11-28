<?php

namespace App\Modules\Api\Modules\PlanBilling\Routes;

use App\Modules\Api\Modules\PlanBilling\Controller;

class Routes
{
    public function routes($router): void
    {
        // Tenant owner / platform_admin (role checked in controller)
        $router->addRoute('/api/billing/checkout', Controller::class, 'checkout', ['cors', 'jwt'], ['POST']);
        $router->addRoute('/api/billing/fulfill', Controller::class, 'fulfill', ['cors', 'jwt'], ['POST']);
        // Stripe server-to-server — HMAC only; no CORS, no JWT
        $router->addRoute('/api/billing/webhook', Controller::class, 'webhook', [], ['POST']);
    }
}
