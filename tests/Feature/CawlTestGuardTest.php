<?php

namespace Tests\Feature;

use App\Services\CawlPaymentService;
use LogicException;
use Mockery;
use Mockery\Exception\InvalidCountException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CawlTestGuardTest extends TestCase
{
    /**
     * @param  array<int, mixed>  $arguments
     */
    #[DataProvider('cawlCalls')]
    public function test_an_unmocked_cawl_call_is_reported_even_when_its_exception_is_caught(string $method, array $arguments): void
    {
        try {
            app(CawlPaymentService::class)->{$method}(...$arguments);
            $this->fail('The unmocked CAWL call did not throw.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('without mocking', $exception->getMessage());
        }

        $container = Mockery::getContainer();
        // Detach the failed expectation, otherwise it would also fail this test at teardown.
        Mockery::resetContainer();

        $this->expectException(InvalidCountException::class);
        $this->expectExceptionMessage($method);

        $container->mockery_verify();
    }

    /**
     * @return array<string, array{string, array<int, mixed>}>
     */
    public static function cawlCalls(): array
    {
        return [
            'create checkout' => ['createHostedCheckout', [2000, 'REF', 'https://return.example', 'https://webhook.example']],
            'checkout status' => ['getHostedCheckoutStatus', ['hco']],
            'payment status' => ['getPaymentStatus', ['pay']],
            'capture' => ['capturePayment', ['pay', 2000]],
            'webhook' => ['unmarshalWebhook', ['{}', []]],
        ];
    }
}
