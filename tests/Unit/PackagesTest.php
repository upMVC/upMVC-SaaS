<?php

namespace Tests\Unit;

use BitsHost\UpmvcPayments\PaymentsServiceProvider;
use BitsHost\UpmvcSaas\SaasServiceProvider;
use PHPUnit\Framework\TestCase;

class PackagesTest extends TestCase
{
    public function test_packages_php_registers_saas_and_payments_providers(): void
    {
        $path = dirname(__DIR__, 2) . '/src/Etc/packages.php';
        $this->assertFileExists($path);

        /** @var list<class-string> $providers */
        $providers = require $path;
        $this->assertIsArray($providers);
        $this->assertContains(SaasServiceProvider::class, $providers);
        $this->assertContains(PaymentsServiceProvider::class, $providers);
    }

    public function test_plan_billing_and_payments_pack_autoload(): void
    {
        $this->assertTrue(class_exists(\App\Modules\Api\Modules\PlanBilling\Controller::class));
        $this->assertTrue(class_exists(\BitsHost\UpmvcPayments\PaymentRecord::class));
        $this->assertTrue(class_exists(\BitsHost\UpmvcPayments\Gateway\GatewayResolver::class));
    }

    public function test_webhook_route_has_no_cors_middleware(): void
    {
        $src = (string) file_get_contents(
            dirname(__DIR__, 2) . '/src/Modules/Api/Modules/PlanBilling/Routes/Routes.php'
        );
        $this->assertMatchesRegularExpression(
            "/addRoute\\(\\s*'\\/api\\/billing\\/webhook'\\s*,\\s*Controller::class\\s*,\\s*'webhook'\\s*,\\s*\\[\\]\\s*,/",
            $src
        );
    }

    public function test_locked_upmvc_is_at_least_2_7_1(): void
    {
        $lock = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.lock'),
            true
        );
        $this->assertIsArray($lock);
        $version = null;
        foreach ($lock['packages'] ?? [] as $pkg) {
            if (($pkg['name'] ?? '') === 'bitshost/upmvc') {
                $version = (string) ($pkg['version'] ?? '');
                break;
            }
        }
        $this->assertNotNull($version);
        $this->assertTrue(
            version_compare(ltrim($version, 'v'), '2.7.1', '>='),
            "Expected bitshost/upmvc >= 2.7.1, got {$version}"
        );
    }
}
