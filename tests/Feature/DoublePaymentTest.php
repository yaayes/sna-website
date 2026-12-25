<?php

namespace Tests\Feature;

use App\Actions\RefreshPaymentStatus;
use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\FormSubmission;
use App\Models\Member;
use App\Models\Payment;
use App\Models\SoutienForm;
use App\Notifications\FormSubmissionConfirmationNotification;
use App\Services\CawlPaymentService;
use ErrorException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use OnlinePayments\Sdk\Domain\ErrorResponse;
use OnlinePayments\Sdk\ReferenceException;
use OnlinePayments\Sdk\ValidationException;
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

    private bool $cancelWorks = true;

    private bool $cawlAnswers = true;

    private bool $cawlKnowsTheCheckout = true;

    private int $statusChecks = 0;

    /** @var array<int, string> */
    private array $captured = [];

    /** @var array<int, string> */
    private array $released = [];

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

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_a_payment_already_received_is_not_asked_for_twice(string $form, array $payload): void
    {
        $this->submit($form, $payload);
        Payment::sole()->update(['status' => 'captured']);

        $this->assertStatusPage($this->submit($form, $payload), 'confirmed');
        $this->assertSame(1, Payment::count());

        $this->travel(2)->days();
        $this->submit($form, $payload);

        $this->assertSame(2, Payment::count());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_a_second_payment_is_blocked_while_cawl_does_not_answer(string $form, array $payload): void
    {
        $this->submit($form, $payload);
        $this->cawlAnswers = false;

        $this->from(route("forms.{$form}.page"))->post(route("forms.{$form}.store"), $payload)
            ->assertRedirect(route("forms.{$form}.page"))
            ->assertSessionHasErrors('payment');

        $this->assertSame(1, Payment::count());
    }

    public function test_the_other_payments_are_not_checked_once_cawl_fails_to_answer(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->cawlStatus = 'IN_PROGRESS';
        $this->submit('soutien', $payload);
        $this->submit('soutien', $payload);
        $this->cawlAnswers = false;
        $this->statusChecks = 0;

        $this->post(route('forms.soutien.store'), $payload)->assertSessionHasErrors('payment');

        $this->assertSame(1, $this->statusChecks);
    }

    public function test_cawl_calls_give_up_when_nothing_answers(): void
    {
        // Accepts connections, but never replies.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        config([
            'cawl.api_key' => 'key', 'cawl.api_secret' => 'secret', 'cawl.merchant_id' => 'merchant', 'cawl.env' => 'test',
            'cawl.endpoints.test' => 'https://'.stream_socket_get_name($server, false),
            'cawl.read_timeout' => 1,
        ]);
        $this->forgetMock(CawlPaymentService::class);
        $startedAt = microtime(true);

        try {
            app(CawlPaymentService::class)->getPaymentStatus('payment');
            $this->fail('The call should have timed out.');
        } catch (ErrorException) {
            $this->assertLessThan(5, microtime(true) - $startedAt);
        }
    }

    public function test_the_24_hours_are_counted_from_when_the_payment_was_received(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        Payment::sole()->update(['status' => 'authorized']);
        $this->travel(23)->hours();
        Payment::sole()->update(['status' => 'captured']);

        $this->assertStatusPage($this->submit('soutien', $payload), 'confirmed');
        $this->travel(2)->hours();
        $this->submit('soutien', $payload);

        $this->assertSame(2, Payment::count());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_correcting_the_email_on_a_retry_does_not_allow_a_second_payment(string $form, array $payload): void
    {
        $wrong = $payload;
        data_set($wrong, $form === 'adhesion' ? 'aidants.0.email' : 'email', 'faute@exemple.fr');
        $this->cawlStatus = 'IN_PROGRESS';
        $this->submit($form, $wrong);
        $this->returnFromPayment();
        $retriedForm = FormSubmission::sole()->formable;
        $this->cawlStatus = 'CAPTURED';

        $response = $this->submit($form, [...$payload, 'pending_form_id' => $retriedForm->id]);

        $this->assertStatusPage($response, 'confirmed');
        $this->assertSame(1, Payment::count());
        $this->assertNotSame('faute@exemple.fr', $retriedForm->fresh()->email);
        $this->assertSame($retriedForm->fresh()->email, FormSubmission::sole()->email);
    }

    public function test_a_form_paid_long_ago_is_not_taken_over_by_someone_else(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        $paidForm = FormSubmission::sole()->formable;
        Payment::sole()->update(['status' => 'captured']);
        $this->travel(2)->days();

        $this->submit('soutien', [...$payload, 'name' => 'Paul Martin', 'email' => 'paul@exemple.fr', 'pending_form_id' => $paidForm->id]);

        $this->assertSame(2, Payment::count());
        $this->assertSame('marie@exemple.fr', $paidForm->fresh()->email);
    }

    public function test_the_answers_are_kept_when_the_return_page_cannot_confirm_the_payment(): void
    {
        $this->submit('adhesion', self::adhesionPayload());
        $this->cawlAnswers = false;

        $this->returnFromPayment()->assertInertia(fn ($page) => $page->where('status', 'unconfirmed')->where('formUrl', route('forms.adhesion.page')));

        $this->get(route('forms.adhesion.page'))->assertInertia(fn ($page) => $page->where('prefillData.aidants.0.prenom', 'Marie'));
    }

    public function test_a_checkout_that_cawl_no_longer_knows_does_not_block(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        $this->cawlKnowsTheCheckout = false;

        $this->submit('soutien', $payload);

        $this->assertSame(2, Payment::count());
    }

    public function test_only_one_of_several_authorised_payments_is_collected(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->cawlStatus = 'IN_PROGRESS';
        $this->submit('soutien', $payload);
        $this->submit('soutien', $payload);
        $this->submit('soutien', $payload);
        [$first, $second, $third] = Payment::oldest('id')->get()->all();
        $third->update(['cawl_payment_id' => 'payment-third', 'status_code' => 5]);
        $this->cawlStatus = 'PENDING_CAPTURE';
        $this->captureWorks = true;

        $this->assertStatusPage($this->submit('soutien', $payload), 'confirmed');

        $this->assertSame(["payment-{$first->hosted_checkout_id}"], $this->captured);
        $this->assertSame(['payment-third'], $this->released);
        $this->assertSame(['authorized', 'pending', 'cancelled'], [$first->fresh()->status, $second->fresh()->status, $third->fresh()->status]);
    }

    public function test_an_expired_authorisation_is_released_and_no_longer_blocks(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        $this->returnFromPayment();
        $payment = Payment::sole();

        $this->travel(6)->days();
        $this->assertStatusPage($this->submit('soutien', $payload), 'awaiting_capture');
        $this->assertSame([], $this->released);

        $this->travel(1)->days();
        $this->submit('soutien', $payload);

        $this->assertSame(2, Payment::count());
        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame([$payment->fresh()->cawl_payment_id], $this->released);
    }

    public function test_the_confirmation_goes_to_the_email_corrected_on_a_retry(): void
    {
        $this->submit('adhesion', self::adhesionPayload(['email' => 'faute@exemple.fr']));
        $this->returnFromPayment();
        $this->captureWorks = true;

        $response = $this->submit('adhesion', [...self::adhesionPayload(), 'pending_form_id' => AidantAdhesionForm::sole()->id]);

        $this->assertStatusPage($response, 'confirmed');
        $form = AidantAdhesionForm::sole();
        $this->assertSame(['marie@exemple.fr', 'marie@exemple.fr'], [$form->email, $form->aidants[0]['email']]);
        $this->assertSame('marie@exemple.fr', FormSubmission::sole()->email);
        $this->assertSame('marie@exemple.fr', Member::sole()->email);
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
        Notification::assertSentOnDemand(
            FormSubmissionConfirmationNotification::class,
            fn ($notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'marie@exemple.fr',
        );
    }

    public function test_the_confirmation_is_sent_again_when_the_email_is_corrected_after_the_payment(): void
    {
        $this->submit('adhesion', self::adhesionPayload(['email' => 'faute@exemple.fr']));
        $this->captureWorks = true;
        $this->returnFromPayment();

        $response = $this->submit('adhesion', [...self::adhesionPayload(), 'pending_form_id' => AidantAdhesionForm::sole()->id]);

        $this->assertStatusPage($response, 'confirmed');
        $this->assertSame('marie@exemple.fr', AidantAdhesionForm::sole()->member->email);
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 2);
    }

    public function test_a_payment_for_last_year_does_not_replace_the_adhesion_for_this_year(): void
    {
        $this->travelTo('2026-12-31 22:00');
        $this->submit('adhesion', self::adhesionPayload());
        $this->returnFromPayment();
        $lastYear = AidantAdhesionForm::sole();
        $this->travelTo('2027-01-01 09:00');

        $this->submit('adhesion', [...self::adhesionPayload(), 'pending_form_id' => $lastYear->id]);

        $this->assertSame(2, Payment::count());
        $this->assertSame(2027, AidantAdhesionForm::latest('id')->first()->membershipYear());
        $this->assertSame(1, $lastYear->submission->payments()->count());
    }

    public function test_an_adhesion_covered_by_a_coupon_is_saved_while_its_donation_waits(): void
    {
        Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $this->submit('adhesion', self::adhesionPayload());
        $this->returnFromPayment();
        $payload = [...self::adhesionPayload(), 'coupon_code' => 'GRATUIT', 'don_amount' => '10'];

        $this->assertStatusPage($this->submit('adhesion', $payload), 'adhesion_saved');

        $this->assertSame(1, Payment::count());
        $this->assertTrue(Member::sole()->hasMembershipFor(now()->year));
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);

        // The page saves a draft before the form is submitted again.
        $draft = $this->postJson(route('forms.adhesion.draft.save'), ['step' => 1, 'aidants' => $payload['aidants'], 'aides' => $payload['aides']])->json();
        $again = [...$payload, 'draft_token' => $draft['draft_token'], 'pending_form_id' => $draft['draft_id']];

        $this->assertStatusPage($this->submit('adhesion', $again), 'adhesion_saved');
        $this->assertSame(1, AidantAdhesionForm::where('status', AidantAdhesionForm::STATUS_COMPLETED)->count());
        Notification::assertSentOnDemandTimes(FormSubmissionConfirmationNotification::class, 1);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function freeAdhesions(): array
    {
        return ['without a donation' => [[]], 'with a donation' => [['don_amount' => '10']]];
    }

    /**
     * @param  array<string, mixed>  $donation
     */
    #[DataProvider('freeAdhesions')]
    public function test_the_fee_is_no_longer_collected_once_a_coupon_covers_it(array $donation): void
    {
        Coupon::factory()->create(['code' => 'GRATUIT', 'discount_cents' => 2000]);
        $this->submit('adhesion', self::adhesionPayload());
        $this->returnFromPayment();
        $payment = Payment::sole();

        $this->submit('adhesion', [...self::adhesionPayload(), 'coupon_code' => 'GRATUIT', ...$donation]);

        $this->assertSame('cancelled', $payment->fresh()->status);
        $this->assertSame([$payment->fresh()->cawl_payment_id], $this->released);
        $this->assertTrue(Member::sole()->hasMembershipFor(now()->year));
    }

    public function test_a_released_payment_is_never_captured_and_is_cancelled_later(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        $this->returnFromPayment();
        $released = Payment::sole();
        Payment::factory()->captured()->create(['form_submission_id' => $released->form_submission_id]);
        $this->cancelWorks = false;
        $this->captureWorks = true;

        $this->assertStatusPage($this->submit('soutien', $payload), 'confirmed');
        $this->assertNotNull($released->fresh()->release_requested_at);
        $this->assertSame('pending', $released->fresh()->status);

        $this->artisan('payments:capture-authorised')->assertSuccessful();
        app(RefreshPaymentStatus::class)->record($released->fresh(), 'PENDING_CAPTURE', $released->fresh()->cawl_payment_id, 5);
        $this->assertSame([], $this->captured);

        $this->cancelWorks = true;
        $this->artisan('payments:release')->expectsOutputToContain('1 payment(s) released, 0 still to release.')->assertSuccessful();
        $this->assertSame('cancelled', $released->fresh()->status);
    }

    public function test_a_checkout_paid_after_it_was_given_up_is_cancelled(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->cawlStatus = 'IN_PROGRESS';
        $this->submit('soutien', $payload);
        $open = Payment::sole();
        Payment::factory()->captured()->create(['form_submission_id' => $open->form_submission_id]);
        $this->assertStatusPage($this->submit('soutien', $payload), 'confirmed');
        $this->cawlStatus = 'PENDING_CAPTURE';
        $this->captureWorks = true;

        $this->get('/payment/return?hostedCheckoutId='.$open->hosted_checkout_id);

        $this->assertSame([], $this->captured);
        $this->assertSame('cancelled', $open->fresh()->status);
    }

    public function test_an_old_authorisation_is_not_collected_from_someone_who_has_paid_since(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        $this->returnFromPayment();
        $old = Payment::sole();
        $this->travel(1)->minutes();
        // Paid with another form of the same person.
        $otherForm = SoutienForm::create([...$payload, 'name' => 'DUPONT Marie']);
        $submission = FormSubmission::factory()->create(['email' => $otherForm->email, 'type' => 'soutien', 'formable_type' => SoutienForm::class, 'formable_id' => $otherForm->id]);
        Payment::factory()->captured()->create(['form_submission_id' => $submission->id]);
        $this->travel(2)->days();
        $this->captureWorks = true;

        $this->submit('soutien', $payload);

        $this->assertSame([], $this->captured);
        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertSame(3, Payment::count());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('forms')]
    public function test_the_next_person_on_the_same_browser_gets_their_own_form(string $form, array $payload): void
    {
        $other = $payload;
        data_set($other, $form === 'adhesion' ? 'aidants.0.email' : 'email', 'paul@exemple.fr');
        data_set($other, ['adhesion' => 'aidants.0.prenom', 'soutien' => 'name', 'partenaire' => 'organisation_name'][$form], 'Paul');
        $this->submit($form, $payload);
        $paidForm = FormSubmission::sole()->formable;
        $email = $paidForm->email;

        // Already known as paid, then only found out when the next person submits.
        foreach (['captured', 'pending'] as $status) {
            Payment::oldest('id')->first()->update(['status' => $status]);
            $this->cawlStatus = 'CAPTURED';
            session()->put("{$form}_payment_form_id", $paidForm->id);

            $this->submit($form, [...$other, 'pending_form_id' => $paidForm->id]);

            $this->assertSame($email, $paidForm->fresh()->email);
            $this->assertSame($email, $paidForm->submission->fresh()->email);
            $this->assertSame(2, FormSubmission::count());
            FormSubmission::latest('id')->first()->delete();
        }
    }

    public function test_the_order_of_the_names_does_not_matter_in_a_single_field(): void
    {
        $payload = self::forms()['soutien'][1];
        $this->submit('soutien', $payload);
        $this->returnFromPayment();

        $this->assertStatusPage($this->submit('soutien', [...$payload, 'name' => 'DUPONT  Marie']), 'awaiting_capture');
    }

    public function test_paid_forms_cannot_be_submitted_in_a_loop(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->post(route('forms.soutien.store'))->assertRedirect();
        }

        $this->post(route('forms.adhesion.store'))->assertTooManyRequests();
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
                $this->statusChecks++;
                throw_unless($this->cawlAnswers, new RuntimeException('CAWL is down'));
                throw_unless($this->cawlKnowsTheCheckout, new ReferenceException(404, new ErrorResponse));

                return [
                    'status' => $this->cawlStatus,
                    'status_code' => $this->cawlStatus === 'PENDING_CAPTURE' ? 5 : 46,
                    'cawl_payment_id' => "payment-{$checkoutId}",
                    'raw' => [],
                ];
            });
            $mock->shouldReceive('getPaymentStatus')->andReturnUsing(fn (): array => ['status' => $this->cawlStatus, 'status_code' => 5]);
            $mock->shouldReceive('capturePayment')->andReturnUsing(function (string $paymentId): void {
                throw_unless($this->captureWorks, new ValidationException(400, new ErrorResponse));
                $this->captured[] = $paymentId;
            });
            $mock->shouldReceive('cancelPayment')->andReturnUsing(function (string $paymentId): void {
                throw_unless($this->cancelWorks, new ValidationException(400, new ErrorResponse));
                $this->released[] = $paymentId;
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
