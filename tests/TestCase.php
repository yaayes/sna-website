<?php

namespace Tests;

use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use LogicException;
use Mockery;
use Mockery\MockInterface;

abstract class TestCase extends BaseTestCase
{
    /**
     * Bind a CAWL client that must never be called, so a test that reaches the payment
     * platform without mocking it fails instead of calling the real CAWL API. Mockery checks
     * this again at teardown, so the test fails even when the application caught the exception.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->instance(CawlPaymentService::class, Mockery::mock(CawlPaymentService::class, function (MockInterface $mock): void {
            // One call per method: shouldNotReceive() ignores every name after the first.
            foreach (array_diff(get_class_methods(CawlPaymentService::class), ['__construct']) as $method) {
                $mock->shouldNotReceive($method)
                    ->andThrow(new LogicException('This test calls CAWL without mocking CawlPaymentService.'));
            }
        }));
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
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn([
                'status' => 'IN_PROGRESS', 'status_code' => null, 'cawl_payment_id' => null, 'raw' => [],
            ]);
        });
    }
}
