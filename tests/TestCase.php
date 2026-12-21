<?php

namespace Tests;

use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use Mockery;
use Mockery\MockInterface;

abstract class TestCase extends BaseTestCase
{
    /**
     * Bind a CAWL client without expectations, so a test that reaches the payment
     * platform without mocking it fails instead of calling the real CAWL API.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->instance(CawlPaymentService::class, Mockery::mock(CawlPaymentService::class));
    }

    protected function skipUnlessFortifyFeature(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * Let any number of hosted checkouts be created, each redirecting to a fake CAWL page.
     */
    protected function fakeCawlHostedCheckout(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->andReturn([
                'hosted_checkout_id' => 'hco_fake',
                'redirect_url' => 'https://payment.example/checkout',
                'returnmac' => 'mac',
            ]);
        });
    }
}
