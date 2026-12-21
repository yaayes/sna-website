<?php

namespace Tests\Feature;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\FormAccessToken;
use App\Models\FormSubmission;
use App\Models\Payment;
use App\Notifications\FormSubmissionConfirmationNotification;
use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

class AdhesionPaymentRetryTest extends TestCase
{
    use RefreshDatabase;

    // ─── Corrected email ────────────────────────────────────────────────────────

    public function test_confirmation_goes_to_the_email_corrected_on_a_retry(): void
    {
        Notification::fake();
        $this->mockCawl(['CANCELLED', 'CAPTURED']);

        $this->submit(['email' => 'mauvaise@exemple.fr']);
        $this->returnFromPayment();
        $this->submit(['email' => 'bonne@exemple.fr'], ['pending_form_id' => AidantAdhesionForm::sole()->id]);
        $this->returnFromPayment();

        $this->assertSame('bonne@exemple.fr', FormSubmission::sole()->email);
        $this->assertSame('bonne@exemple.fr', FormAccessToken::sole()->email);
        $this->assertConfirmationsSentTo(['bonne@exemple.fr']);
    }

    public function test_confirmation_is_sent_again_when_the_first_one_went_to_the_wrong_email(): void
    {
        Notification::fake();
        Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $this->mockCawl(['CANCELLED', 'CAPTURED']);

        $this->submit(['email' => 'mauvaise@exemple.fr'], ['coupon_code' => 'GRATUIT', 'don_amount' => '10']);
        $this->returnFromPayment();
        $this->submit(['email' => 'bonne@exemple.fr'], [
            'coupon_code' => 'GRATUIT',
            'don_amount' => '10',
            'pending_form_id' => AidantAdhesionForm::sole()->id,
        ]);
        $this->returnFromPayment();

        $this->assertConfirmationsSentTo(['mauvaise@exemple.fr', 'bonne@exemple.fr']);

        $oldLink = FormAccessToken::where('email', 'mauvaise@exemple.fr')->sole();
        $this->get(route('forms.access.show', $oldLink->token))
            ->assertInertia(fn ($page) => $page->has('submissions', 0));
    }

    public function test_confirmation_is_not_sent_twice_when_the_email_is_unchanged(): void
    {
        Notification::fake();
        Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $this->mockCawl(['CANCELLED', 'CAPTURED']);

        $this->submit([], ['coupon_code' => 'GRATUIT', 'don_amount' => '10']);
        $this->returnFromPayment();
        $this->submit([], [
            'coupon_code' => 'GRATUIT',
            'don_amount' => '10',
            'pending_form_id' => AidantAdhesionForm::sole()->id,
        ]);
        $this->returnFromPayment();

        $this->assertConfirmationsSentTo(['marie@exemple.fr']);
    }

    // ─── Discount shown on the page ─────────────────────────────────────────────

    public function test_retry_page_does_not_prefill_a_discount_that_no_longer_applies(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'REDUC10', 'discount_cents' => 1000]);
        $this->mockCawl(['CANCELLED']);

        $this->submit([], ['coupon_code' => 'REDUC10']);
        $coupon->update(['expires_at' => now()->subDay()]);
        $this->returnFromPayment();

        $this->get(route('forms.adhesion.page'))->assertInertia(fn ($page) => $page
            ->where('prefillData.coupon_code', 'REDUC10')
            ->where('prefillData.coupon_discount_cents', 0));
    }

    public function test_retry_page_prefills_a_discount_that_still_applies(): void
    {
        Coupon::factory()->create(['code' => 'REDUC10', 'discount_cents' => 1000]);
        $this->mockCawl(['CANCELLED']);

        $this->submit([], ['coupon_code' => 'REDUC10']);
        $this->returnFromPayment();

        $this->get(route('forms.adhesion.page'))->assertInertia(fn ($page) => $page
            ->where('prefillData.coupon_discount_cents', 1000));
    }

    public function test_retry_page_keeps_the_discount_of_a_completed_adhesion_after_its_coupon_expired(): void
    {
        $coupon = Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $this->mockCawl(['CANCELLED']);

        $this->submit([], ['coupon_code' => 'GRATUIT', 'don_amount' => '10']);
        $coupon->update(['expires_at' => now()->subDay()]);
        $this->returnFromPayment();

        $this->get(route('forms.adhesion.page'))->assertInertia(fn ($page) => $page
            ->where('prefillData.coupon_discount_cents', 2000));
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $statuses  The result of each successive payment attempt.
     */
    private function mockCawl(array $statuses): void
    {
        $checkouts = 0;

        $this->mock(CawlPaymentService::class, function (MockInterface $mock) use ($statuses, &$checkouts): void {
            $mock->shouldReceive('createHostedCheckout')->andReturnUsing(function () use (&$checkouts): array {
                $checkouts++;

                return ['hosted_checkout_id' => "hco_{$checkouts}", 'redirect_url' => 'https://payment.example/checkout', 'returnmac' => 'mac'];
            });
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturn(...array_map(fn (string $status, int $attempt): array => [
                'status' => $status,
                'status_code' => 0,
                'cawl_payment_id' => "90000{$attempt}_1",
                'raw' => [],
            ], $statuses, array_keys($statuses)));
        });
    }

    /**
     * @param  array<string, mixed>  $aidant
     * @param  array<string, mixed>  $overrides
     */
    private function submit(array $aidant = [], array $overrides = []): void
    {
        $this->post(route('forms.adhesion.store'), array_merge([
            'declaration_honneur' => true,
            'consents_rgpd' => true,
            'aidants' => [array_merge([
                'nom' => 'Dupont',
                'prenom' => 'Marie',
                'email' => 'marie@exemple.fr',
                'departement' => '75',
                'aidant_type' => 'parent_handicap',
            ], $aidant)],
            'aides' => [['aide_tranche_age' => 'moins_18']],
        ], $overrides))->assertSessionHasNoErrors();
    }

    private function returnFromPayment(): void
    {
        $this->get('/payment/return?hostedCheckoutId='.Payment::latest('id')->first()->hosted_checkout_id);
    }

    /**
     * @param  list<string>  $emails
     */
    private function assertConfirmationsSentTo(array $emails): void
    {
        $recipients = [];

        Notification::assertSentOnDemand(
            FormSubmissionConfirmationNotification::class,
            function ($notification, $channels, AnonymousNotifiable $notifiable) use (&$recipients): bool {
                $recipients[] = $notifiable->routes['mail'];

                return true;
            },
        );

        $this->assertSame($emails, $recipients);
    }
}
