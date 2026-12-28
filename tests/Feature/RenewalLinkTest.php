<?php

namespace Tests\Feature;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\Member;
use App\Models\Membership;
use App\Notifications\MembershipAlreadyActiveNotification;
use App\Notifications\MembershipRenewalNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RenewalLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-28 10:00');
        Notification::fake();
        config(['cawl.membership_fee_cents' => 2000]);
    }

    // ─── Pages ──────────────────────────────────────────────────────────────────

    #[TestWith(['2026-11-30 12:00', 2026])]
    #[TestWith(['2026-12-01 12:00', 2027])]
    #[TestWith(['2026-12-31 23:30', 2027])]
    #[TestWith(['2027-01-01 12:00', 2027])]
    public function test_pages_offer_the_year_open_for_renewal(string $date, int $year): void
    {
        $this->travelTo($date);

        $this->get('/formulaire/renouvellement')->assertOk()
            ->assertInertia(fn ($page) => $page->component('forms/renewal-link')->where('renewalYear', $year));
        $this->get('/rejoindre')->assertInertia(fn ($page) => $page->where('renewalYear', $year));
        $this->get('/formulaire/adhesion')->assertInertia(fn ($page) => $page->where('renewalYear', $year));
    }

    public function test_the_personal_page_does_not_offer_another_link(): void
    {
        $this->get($this->member('marie@exemple.fr')->renewalUrl(2027))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('forms/adhesion')->missing('renewalYear'));
    }

    // ─── Emails ─────────────────────────────────────────────────────────────────

    public function test_a_member_receives_a_working_personal_link(): void
    {
        Coupon::factory()->forRenewal()->asDefault()->sentInEmail()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);
        $member = $this->member('marie@exemple.fr');

        $this->requestLink(' Marie@Exemple.FR ')->assertRedirect('/formulaire/renouvellement')->assertSessionHasNoErrors();

        Notification::assertCount(1);
        Notification::assertSentOnDemand(
            MembershipRenewalNotification::class,
            function (MembershipRenewalNotification $email, array $channels, AnonymousNotifiable $notifiable) use ($member): bool {
                $mail = $email->toMail($notifiable);
                $html = (string) $mail->render();

                $this->assertSame('marie@exemple.fr', $notifiable->routes['mail']);
                $this->assertTrue($email->member->is($member));
                $this->assertSame('Votre lien pour renouveler votre adhésion au SNA pour 2027', $mail->subject);
                $this->assertStringContainsString('Vous avez demandé votre lien personnel', $html);
                $this->assertStringContainsString('RENOUV10', $html);

                preg_match('/href="([^"]+)" class="cta-button"/', $html, $matches);
                $this->get(html_entity_decode($matches[1]))
                    ->assertOk()
                    ->assertInertia(fn ($page) => $page->component('forms/adhesion')->where('renewal.year', 2027));

                return true;
            },
        );
    }

    public function test_a_member_who_already_renewed_is_told_so(): void
    {
        Membership::factory()->for($this->member('marie@exemple.fr'))->forYear(2027)->create();

        $this->requestLink('marie@exemple.fr');

        Notification::assertCount(1);
        Notification::assertSentOnDemand(
            MembershipAlreadyActiveNotification::class,
            function (MembershipAlreadyActiveNotification $email, array $channels, AnonymousNotifiable $notifiable): bool {
                $mail = $email->toMail($notifiable);

                $this->assertSame('Votre adhésion au SNA pour 2027 est déjà active', $mail->subject);
                $this->assertStringContainsString('votre adhésion 2027 est déjà active', (string) $mail->render());
                $this->assertStringContainsString('favicon-96x96.png', (string) $mail->render());
                $this->assertStringNotContainsString('All rights reserved', (string) $mail->render());
                $this->assertStringContainsString('Bien cordialement,<br>Syndicat National des Aidants', (string) $mail->render());

                return true;
            },
        );
    }

    public function test_members_sharing_an_address_each_receive_their_link(): void
    {
        $members = [$this->member('famille@exemple.fr'), $this->member('famille@exemple.fr')];

        $this->requestLink('famille@exemple.fr');

        $this->assertSame(
            array_column($members, 'id'),
            Notification::sent(new AnonymousNotifiable, MembershipRenewalNotification::class)->pluck('member.id')->all(),
        );
    }

    public function test_the_response_does_not_reveal_who_is_a_member(): void
    {
        $this->member('marie@exemple.fr');
        $known = $this->requestLink('marie@exemple.fr');
        Notification::assertCount(1);

        $unknown = $this->requestLink('inconnu@exemple.fr');
        Notification::assertCount(1);

        foreach ([$known, $unknown] as $response) {
            $response->assertRedirect('/formulaire/renouvellement')->assertSessionHasNoErrors()->assertSessionMissing(['success', 'error']);
        }
    }

    public function test_former_members_and_unpaid_adhesions_receive_nothing(): void
    {
        Membership::factory()->for(Member::factory()->create(['email' => 'ancien@exemple.fr']))->forYear(2025)->create();
        AidantAdhesionForm::factory()->pendingPayment()->create(['email' => 'impaye@exemple.fr']);

        $this->requestLink('ancien@exemple.fr');
        $this->requestLink('impaye@exemple.fr');

        Notification::assertNothingSent();
    }

    public function test_a_request_does_not_count_as_the_campaign(): void
    {
        $this->member('marie@exemple.fr');

        $this->requestLink('marie@exemple.fr');

        $this->assertDatabaseEmpty('renewal_emails');
    }

    // ─── Limits ─────────────────────────────────────────────────────────────────

    public function test_an_address_is_emailed_once_every_five_minutes(): void
    {
        $this->member('marie@exemple.fr');

        $this->requestLink('marie@exemple.fr');
        $this->requestLink('MARIE@exemple.fr')->assertRedirect('/formulaire/renouvellement')->assertSessionHasNoErrors();
        Notification::assertCount(1);

        $this->travel(6)->minutes();
        $this->requestLink('marie@exemple.fr');
        Notification::assertCount(2);
    }

    public function test_a_visitor_cannot_try_many_addresses(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->requestLink("personne{$i}@exemple.fr")->assertSessionHasNoErrors();
        }

        $this->member('marie@exemple.fr');
        $this->requestLink('marie@exemple.fr')->assertSessionHasErrors(['email' => 'Vous avez fait trop de demandes. Réessayez dans une minute.']);
        Notification::assertNothingSent();
    }

    #[TestWith(['', "L'adresse email est obligatoire."])]
    #[TestWith(['marie', "L'adresse email n'est pas valide."])]
    public function test_an_invalid_address_is_refused(string $email, string $message): void
    {
        $this->requestLink($email)->assertSessionHasErrors(['email' => $message]);
    }

    private function member(string $email): Member
    {
        $member = Member::factory()->create(['email' => $email]);
        Membership::factory()->for($member)->forYear(2026)->create();

        return $member;
    }

    private function requestLink(string $email): TestResponse
    {
        return $this->from('/formulaire/renouvellement')->post('/formulaire/renouvellement', ['email' => $email]);
    }
}
