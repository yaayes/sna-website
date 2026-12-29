<?php

namespace Tests\Feature;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\Member;
use App\Models\Membership;
use App\Models\RenewalEmail;
use App\Notifications\MembershipRenewalNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SendRenewalEmailsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00');
        Notification::fake();
        Storage::fake('local')->put('magazine-2026.pdf', '%PDF-1.4 magazine');
        config(['cawl.membership_fee_cents' => 2000]);
        Coupon::factory()->forRenewal()->asDefault()->sentInEmail()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);
    }

    // ─── Campaign ───────────────────────────────────────────────────────────────

    public function test_only_last_years_members_who_have_not_renewed_are_emailed(): void
    {
        $member = $this->member('marie@exemple.fr');
        $renewed = $this->member('renewed@exemple.fr');
        Membership::factory()->for($renewed)->forYear(2027)->create();
        Membership::factory()->for(Member::factory()->create(['email' => 'old@exemple.fr']))->forYear(2025)->create();

        $this->send(1);

        $this->assertSame(['marie@exemple.fr'], $this->emailedAddresses());
        $this->assertDatabaseHas('renewal_emails', ['member_id' => $member->id, 'year' => 2027, 'is_reminder' => false]);
    }

    public function test_running_again_only_emails_the_members_left_out(): void
    {
        $this->member('a@exemple.fr');
        $this->member('b@exemple.fr');
        $this->member('c@exemple.fr');

        $this->send(2, ['--limit' => 2]);
        $this->send(1);

        $this->assertSame(['a@exemple.fr', 'b@exemple.fr', 'c@exemple.fr'], $this->emailedAddresses());
        $this->artisan('app:send-renewal-emails', ['year' => 2027])->expectsOutputToContain('Nobody to email.')->assertSuccessful();
    }

    public function test_emails_are_spread_over_time(): void
    {
        foreach (range(1, 5) as $number) {
            $this->member("member{$number}@exemple.fr");
        }

        $this->send(5, ['--per-minute' => 2]);

        $delays = $this->sentNotifications()->map(fn (MembershipRenewalNotification $email): int => (int) now()->diffInSeconds($email->delay));
        $this->assertSame([0, 30, 60, 90, 120], $delays->all());
    }

    public function test_nothing_is_sent_without_confirmation_or_on_a_dry_run(): void
    {
        $this->member('marie@exemple.fr');

        $this->artisan('app:send-renewal-emails', ['year' => 2027])->expectsConfirmation('Email 1 member(s)?', 'no')->assertFailed();
        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--dry-run' => true])->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertSame(0, RenewalEmail::count());
    }

    public function test_campaign_needs_a_valid_renewal_coupon_unless_told_otherwise(): void
    {
        $this->member('marie@exemple.fr');
        Coupon::query()->update(['is_active' => false]);

        $this->artisan('app:send-renewal-emails', ['year' => 2027])->assertFailed();
        Notification::assertNothingSent();

        $this->send(1, ['--without-coupon' => true]);
        $this->assertSame(['marie@exemple.fr'], $this->emailedAddresses());
    }

    public function test_campaign_and_tests_need_the_magazine_but_reminders_do_not(): void
    {
        $this->member('marie@exemple.fr');
        $this->send(1);
        $this->travel(8)->days();
        $this->member('paul@exemple.fr');
        Storage::disk('local')->delete('magazine-2026.pdf');
        Notification::fake();

        $this->artisan('app:send-renewal-emails', ['year' => 2027])
            ->expectsOutputToContain('The magazine to attach is missing.')
            ->assertFailed();
        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--email' => 'paul@exemple.fr'])->assertFailed();
        Notification::assertNothingSent();

        $this->send(1, ['--reminder' => true]);
        $this->assertSame(['marie@exemple.fr'], $this->emailedAddresses());
        $this->assertSame([], $this->sentNotifications()->first()->toMail(new AnonymousNotifiable)->attachments);
    }

    public function test_default_coupon_alone_is_not_enough_for_the_campaign(): void
    {
        $this->member('marie@exemple.fr');
        Coupon::query()->update(['is_sent_in_email' => false]);

        $this->artisan('app:send-renewal-emails', ['year' => 2027])->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_invalid_arguments_are_refused(): void
    {
        $this->member('marie@exemple.fr');

        $this->artisan('app:send-renewal-emails', ['year' => 2030])->assertExitCode(2);
        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--per-minute' => 0])->assertExitCode(2);
        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--limit' => 'abc'])->assertExitCode(2);

        Notification::assertNothingSent();
    }

    // ─── Reminder ───────────────────────────────────────────────────────────────

    public function test_reminder_goes_to_emailed_members_who_have_not_renewed(): void
    {
        $member = $this->member('marie@exemple.fr');
        $renewed = $this->member('renewed@exemple.fr');
        $this->send(2);
        Membership::factory()->for($renewed)->forYear(2027)->create();
        $this->travelTo('2027-01-10 10:00');
        $this->member('never-emailed@exemple.fr', 2026);
        Notification::fake();

        $this->send(1, ['--reminder' => true]);

        $this->assertSame(['marie@exemple.fr'], $this->emailedAddresses());
        $this->assertTrue($this->sentNotifications()->first()->isReminder);
        $this->assertSame(1, $member->renewalEmails()->where('is_reminder', true)->count());
    }

    public function test_members_emailed_in_the_last_week_are_not_reminded(): void
    {
        $this->member('marie@exemple.fr');
        $this->send(1);
        $this->travel(3)->days();

        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--reminder' => true])
            ->expectsOutputToContain('Nobody to email.')
            ->assertSuccessful();
    }

    // ─── Test email ─────────────────────────────────────────────────────────────

    public function test_a_test_goes_to_one_member_only_and_does_not_count_as_the_campaign(): void
    {
        $this->member('client@exemple.fr');
        $this->member('marie@exemple.fr');

        foreach ([1, 2] as $attempt) {
            $this->artisan('app:send-renewal-emails', ['year' => 2027, '--email' => ' Client@Exemple.fr'])->assertSuccessful();
        }

        $this->assertSame(['client@exemple.fr', 'client@exemple.fr'], $this->emailedAddresses());
        $this->assertSame(0, RenewalEmail::count());

        $this->send(2);
    }

    public function test_a_test_to_an_unknown_or_empty_address_sends_nothing(): void
    {
        $this->member('marie@exemple.fr');

        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--email' => 'nobody@exemple.fr'])->assertFailed();
        $this->artisan('app:send-renewal-emails', ['year' => 2027, '--email' => ''])->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_an_option_typed_without_a_value_does_not_start_the_campaign(): void
    {
        $this->member('marie@exemple.fr');

        $this->artisan('app:send-renewal-emails 2027 --email')->assertExitCode(2);
        $this->artisan('app:send-renewal-emails 2027 --limit')->assertExitCode(2);

        Notification::assertNothingSent();
    }

    // ─── Email ──────────────────────────────────────────────────────────────────

    public function test_invitation_has_the_presidents_message_the_magazine_and_a_working_personal_link(): void
    {
        $member = $this->member('marie@exemple.fr', attributes: ['prenom' => 'Marie']);
        $mail = (new MembershipRenewalNotification($member, 2027))->toMail(new AnonymousNotifiable);
        $html = (string) $mail->render();

        $this->assertSame('En 2027, votre adhésion fait la différence !', $mail->subject);
        $this->assertStringContainsString('Bonjour Marie', $html);
        $this->assertStringContainsString('notre magazine annuel 2026', $html);
        $this->assertStringContainsString('<strong>10 € au lieu de 20 €</strong> avec le code exclusif <strong>RENOUV10</strong>', $html);
        $this->assertStringContainsString('Il est appliqué automatiquement', $html);
        $this->assertStringNotContainsString('valable jusqu', $html);
        $this->assertStringContainsString('Sonia JABRI', $html);
        $this->assertSame([[
            'file' => Storage::disk('local')->path('magazine-2026.pdf'),
            'options' => ['as' => 'Magazine SNA 2026.pdf', 'mime' => 'application/pdf'],
        ]], $mail->attachments);

        preg_match('/href="([^"]+)" class="cta-button"/', $html, $matches);
        $this->assertStringContainsString(">{$matches[1]}</a>", $html);
        $this->get(html_entity_decode($matches[1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('forms/adhesion')->where('renewal.year', 2027));
    }

    public function test_invitation_asks_to_type_a_code_that_the_page_does_not_apply(): void
    {
        Coupon::query()->update(['is_default' => false, 'expires_at' => '2027-02-01']);
        $email = new MembershipRenewalNotification($this->member('marie@exemple.fr'), 2027);

        $html = (string) $email->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString('Saisissez-le dans le champ', $html);
        $this->assertStringContainsString('31 janvier 2027', $html);
        $this->assertStringNotContainsString('appliqué automatiquement', $html);
        $this->assertStringNotContainsString('à la place', $html);

        Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'AUTRE5', 'discount_cents' => 500]);

        $html = (string) $email->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString('à la place de celui qui y figure déjà', $html);
        $this->assertStringNotContainsString('AUTRE5', $html);
    }

    public function test_invitation_does_not_mention_a_code_when_no_coupon_is_valid(): void
    {
        Coupon::query()->update(['is_active' => false]);
        $mail = (new MembershipRenewalNotification($this->member('marie@exemple.fr'), 2027))->toMail(new AnonymousNotifiable);

        $this->assertStringNotContainsString('code exclusif', (string) $mail->render());
    }

    public function test_reminder_shows_the_price_and_a_working_personal_link(): void
    {
        Coupon::query()->update(['expires_at' => '2027-02-01']);
        $member = $this->member('marie@exemple.fr', attributes: ['prenom' => 'Marie']);
        $mail = (new MembershipRenewalNotification($member, 2027, isReminder: true))->toMail(new AnonymousNotifiable);
        $html = (string) $mail->render();

        $this->assertSame('Rappel : votre adhésion au SNA pour 2027', $mail->subject);
        $this->assertStringContainsString('Bonjour Marie', $html);
        $this->assertStringContainsString('20 €', $html);
        $this->assertStringContainsString('RENOUV10', $html);
        $this->assertStringContainsString('−10 €', $html);
        $this->assertStringContainsString('31 janvier 2027', $html);
        $this->assertStringContainsString('Bien cordialement,<br>Syndicat National des Aidants', $html);
        $this->assertStringContainsString('appliquée automatiquement', $html);

        preg_match('/href="([^"]+)" class="cta-button"/', $html, $matches);
        $this->get(html_entity_decode($matches[1]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('forms/adhesion')->where('renewal.year', 2027));
    }

    public function test_email_asks_to_type_a_coupon_that_the_page_does_not_apply(): void
    {
        Coupon::query()->update(['is_default' => false]);
        $email = new MembershipRenewalNotification($this->member('marie@exemple.fr'), 2027, isReminder: true);

        $html = (string) $email->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString('saisissez le code <strong>RENOUV10</strong>', $html);
        $this->assertStringNotContainsString('appliquée automatiquement', $html);
        $this->assertStringNotContainsString('à la place', $html);

        Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'AUTRE5', 'discount_cents' => 500]);

        $html = (string) $email->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString('à la place de celui qui y figure déjà', $html);
        $this->assertStringContainsString('−10 €', $html);
        $this->assertStringNotContainsString('AUTRE5', $html);
    }

    #[TestWith(['2027-11-15 10:00', 2028, 2027])]
    #[TestWith(['2027-12-01 10:00', 2027, 2028])]
    public function test_campaign_is_only_for_the_year_the_website_renews(string $date, int $refusedYear, int $acceptedYear): void
    {
        $this->travelTo($date);
        Storage::disk('local')->put('magazine-'.($acceptedYear - 1).'.pdf', '%PDF-1.4 magazine');

        $this->artisan('app:send-renewal-emails', ['year' => $refusedYear, '--dry-run' => true])
            ->expectsOutputToContain("Members can only renew for {$acceptedYear}")
            ->assertExitCode(2);
        $this->artisan('app:send-renewal-emails', ['year' => $acceptedYear, '--dry-run' => true])->assertSuccessful();
    }

    public function test_email_only_asks_to_pay_when_something_is_left_to_pay(): void
    {
        $email = new MembershipRenewalNotification($this->member('marie@exemple.fr'), 2027, isReminder: true);

        $this->assertStringContainsString('puis de régler votre cotisation', (string) $email->toMail(new AnonymousNotifiable)->render());

        Coupon::query()->update(['discount_cents' => 2000]);

        $html = (string) $email->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString('puis de valider votre renouvellement', $html);
        $this->assertStringNotContainsString('régler votre cotisation', $html);
    }

    public function test_reminder_names_the_coupon_kept_on_the_unpaid_renewal(): void
    {
        $member = $this->member('marie@exemple.fr');
        $firstCoupon = Coupon::factory()->forRenewal()->create(['code' => 'ANCIEN5', 'discount_cents' => 500]);
        AidantAdhesionForm::factory()->renewalFor(2027)->pendingPayment()->create(['member_id' => $member->id, 'coupon_id' => $firstCoupon->id, 'coupon_code' => 'ANCIEN5']);
        $reminder = new MembershipRenewalNotification($member, 2027, isReminder: true);

        $html = (string) $reminder->toMail(new AnonymousNotifiable)->render();
        $this->assertStringNotContainsString('appliquée automatiquement', $html);
        $this->assertStringContainsString('à la place de celui qui y figure déjà', $html);
        $this->get($member->renewalUrl(2027))->assertInertia(fn ($page) => $page->where('prefillData.coupon_code', 'ANCIEN5'));

        $firstCoupon->update(['is_active' => false]);

        $this->assertStringContainsString('appliquée automatiquement', (string) $reminder->toMail(new AnonymousNotifiable)->render());
        $this->get($member->renewalUrl(2027))->assertInertia(fn ($page) => $page->where('prefillData.coupon_code', 'RENOUV10'));
    }

    public function test_email_without_coupon_shows_the_full_price_only(): void
    {
        Coupon::query()->delete();
        $mail = (new MembershipRenewalNotification($this->member('marie@exemple.fr'), 2027, isReminder: true))->toMail(new AnonymousNotifiable);

        $this->assertSame('Rappel : votre adhésion au SNA pour 2027', $mail->subject);
        $this->assertStringContainsString('20 €', (string) $mail->render());
        $this->assertStringNotContainsString('Réduction', (string) $mail->render());
    }

    public function test_email_is_dropped_if_the_member_renewed_while_it_was_queued(): void
    {
        $member = $this->member('marie@exemple.fr');
        $email = new MembershipRenewalNotification($member, 2027);
        $this->assertTrue($email->shouldSend(new AnonymousNotifiable, 'mail'));

        Membership::factory()->for($member)->forYear(2027)->create();

        $this->assertFalse($email->shouldSend(new AnonymousNotifiable, 'mail'));
    }

    public function test_an_email_that_failed_is_sent_by_the_next_run(): void
    {
        $this->member('marie@exemple.fr');
        $this->send(1);

        $this->sentNotifications()->first()->failed(new RuntimeException('SMTP down'));

        $this->send(1);
    }

    public function test_a_failed_test_does_not_erase_the_campaign(): void
    {
        $member = $this->member('marie@exemple.fr');
        $this->send(1);

        (new MembershipRenewalNotification($member, 2027))->failed(new RuntimeException('SMTP down'));

        $this->assertSame(1, RenewalEmail::count());
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function member(string $email, int $year = 2026, array $attributes = []): Member
    {
        $member = Member::factory()->create(['email' => $email, ...$attributes]);
        Membership::factory()->for($member)->forYear($year)->create();

        return $member;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function send(int $expectedCount, array $options = []): void
    {
        $this->artisan('app:send-renewal-emails', ['year' => 2027, ...$options])
            ->expectsConfirmation("Email {$expectedCount} member(s)?", 'yes')
            ->expectsOutputToContain("{$expectedCount} email(s) queued.")
            ->assertSuccessful();
    }

    /**
     * @return array<int, string>
     */
    private function emailedAddresses(): array
    {
        $addresses = [];
        Notification::assertSentOnDemand(MembershipRenewalNotification::class, function ($notification, $channels, $notifiable) use (&$addresses): bool {
            $addresses[] = $notifiable->routes['mail'];

            return true;
        });

        return $addresses;
    }

    private function sentNotifications(): Collection
    {
        return Notification::sent(new AnonymousNotifiable, MembershipRenewalNotification::class);
    }
}
