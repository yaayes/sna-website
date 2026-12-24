<?php

namespace Tests\Feature;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\Payment;
use App\Notifications\FormSubmissionConfirmationNotification;
use App\Services\CawlPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * Nobody must be able to pay a second time while their first payment may still be collected.
 */
class DoublePaymentTest extends TestCase
{
    use RefreshDatabase;

    private string $cawlStatus = 'PENDING_CAPTURE';

    private bool $captureWorks = false;

    private bool $cawlAnswers = true;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['cawl.membership_fee_cents' => 2000, 'cawl.partenaire_fee_cents' => 10000]);
        $this->fakeCawl();
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function forms(): array
    {
        return [
            'adhesion' => ['adhesion', self::adhesionPayload()],
            'soutien' => ['soutien', [
                'name' => 'Marie Dupont', 'address' => '1 rue de Test, Paris', 'email' => 'marie@exemple.fr',
                'phone' => '0102030405', 'consents_email' => true, 'consents_rgpd' => true,
            ]],
            'partenaire' => ['partenaire', [
                'organisation_name' => 'Association Test', 'legal_status' => 'Association', 'address' => '2 avenue de Test, Lyon',
                'phone' => '0102030406', 'email' => 'partenaire@exemple.fr', 'contact_name' => 'Jean Martin',
                'partnership_moral' => true, 'partnership_moral_details' => 'Communication', 'partnership_technical' => false,
                'partnership_financial' => false, 'objectives' => 'Soutenir les aidants.', 'commitment_projects' => true,
                'commitment_communication' => false, 'commitment_expertise' => false, 'consents_email' => true, 'consents_rgpd' => true,
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_a_second_payment_is_blocked_while_the_first_awaits_its_capture(string $form, array $payload): void
    {
        $this->submit($form, $payload);
        $this->assertStatusPage($this->returnFromPayment(), 'awaiting_capture');

        $this->assertStatusPage($this->submit($form, $payload), 'awaiting_capture');

        $this->assertSame(1, Payment::count());
        Notification::assertNothingSent();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_submitting_again_confirms_the_first_payment_once_it_can_be_captured(string $form, array $payload): void
    {
        $this->submit($form, $payload);
        $this->returnFromPayment();
        $this->captureWorks = true;

        $this->assertStatusPage($this->submit($form, $payload), 'confirmed');

        // Collected as far as we know, until the webhook turns it into "captured".
        $this->assertSame('authorized', Payment::sole()->status);
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_an_abandoned_or_refused_payment_can_be_tried_again(string $form, array $payload): void
    {
        $this->submit($form, $payload);
        $this->cawlStatus = 'IN_PROGRESS';
        $this->submit($form, $payload);
        $this->cawlStatus = 'REJECTED';
        $this->submit($form, $payload);

        $this->assertSame(3, Payment::count());
    }

    public function test_the_same_person_is_recognised_despite_capitals_and_accents(): void
    {
        $this->submit('adhesion', self::adhesionPayload(['prenom' => 'Zoé', 'nom' => 'Lefèvre']));
        $this->returnFromPayment();

        $response = $this->submit('adhesion', self::adhesionPayload(['prenom' => 'ZOE', 'nom' => 'Lefevre', 'email' => 'Marie@Exemple.fr']));

        $this->assertStatusPage($response, 'awaiting_capture');
    }

    public function test_someone_else_with_the_same_email_can_pay(): void
    {
        $this->submit('adhesion', self::adhesionPayload());
        $this->returnFromPayment();

        $this->submit('adhesion', self::adhesionPayload(['prenom' => 'Paul']));

        $this->assertSame(2, Payment::count());
        $this->assertSame('pending', Payment::oldest('id')->first()->status);
    }

    public function test_correcting_the_name_on_a_retry_does_not_allow_a_second_payment(): void
    {
        $this->submit('adhesion', self::adhesionPayload());
        $this->returnFromPayment();

        $response = $this->submit('adhesion', [
            ...self::adhesionPayload(['prenom' => 'Marianne', 'email' => 'autre@exemple.fr']),
            'pending_form_id' => AidantAdhesionForm::sole()->id,
        ]);

        $this->assertStatusPage($response, 'awaiting_capture');
        $this->assertSame('Marie', AidantAdhesionForm::sole()->prenom);
    }

    public function test_an_adhesion_with_nothing_to_pay_is_never_blocked(): void
    {
        Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $this->submit('adhesion', self::adhesionPayload());
        $this->returnFromPayment();

        $this->submit('adhesion', [...self::adhesionPayload(), 'coupon_code' => 'GRATUIT'])->assertRedirect();

        $this->assertSame(AidantAdhesionForm::STATUS_COMPLETED, AidantAdhesionForm::latest('id')->first()->status);
    }

    public function test_return_page_says_so_when_cawl_does_not_answer(): void
    {
        $this->submit('soutien', self::forms()['soutien'][1]);
        $this->cawlAnswers = false;

        $this->assertStatusPage($this->returnFromPayment(), 'unconfirmed');
        $this->assertSame('pending', Payment::sole()->status);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    private function fakeCawl(): void
    {
        $this->mock(CawlPaymentService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createHostedCheckout')->andReturnUsing(fn (): array => [
                'hosted_checkout_id' => fake()->uuid(),
                'redirect_url' => 'https://payment.example/checkout',
                'returnmac' => 'mac',
            ]);
            $mock->shouldReceive('getHostedCheckoutStatus')->andReturnUsing(function (string $checkoutId): array {
                throw_unless($this->cawlAnswers, new RuntimeException('CAWL is down'));

                return [
                    'status' => $this->cawlStatus,
                    'status_code' => $this->cawlStatus === 'PENDING_CAPTURE' ? 5 : 46,
                    'cawl_payment_id' => "payment-{$checkoutId}",
                    'raw' => [],
                ];
            });
            $mock->shouldReceive('capturePayment')->andReturnUsing(function (): void {
                throw_unless($this->captureWorks, new RuntimeException('Capture failed'));
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function submit(string $form, array $payload): TestResponse
    {
        return $this->post(route("forms.{$form}.store"), $payload)->assertSessionHasNoErrors();
    }

    private function returnFromPayment(): TestResponse
    {
        return $this->get('/payment/return?hostedCheckoutId='.Payment::latest('id')->first()->hosted_checkout_id);
    }

    private function assertStatusPage(TestResponse $response, string $status): void
    {
        $response->assertOk()->assertInertia(fn ($page) => $page->component('payment/status')->where('status', $status));
    }

    /**
     * @param  array<string, mixed>  $aidant
     * @return array<string, mixed>
     */
    private static function adhesionPayload(array $aidant = []): array
    {
        return [
            'declaration_honneur' => true,
            'consents_rgpd' => true,
            'aidants' => [['nom' => 'Dupont', 'prenom' => 'Marie', 'email' => 'marie@exemple.fr', 'departement' => '75', 'aidant_type' => 'parent_handicap', ...$aidant]],
            'aides' => [['aide_tranche_age' => 'moins_18']],
        ];
    }
}
