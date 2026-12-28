<?php

namespace Tests\Feature;

use App\Models\AidantAdhesionForm;
use App\Models\Coupon;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CouponScopeTest extends TestCase
{
    use RefreshDatabase;

    // ─── Model ──────────────────────────────────────────────────────────────────

    public function test_coupons_are_adhesion_coupons_unless_specified(): void
    {
        $coupon = Coupon::create(['code' => 'LEGACY', 'discount_cents' => 2000, 'is_active' => true]);

        $this->assertSame(Coupon::SCOPE_ADHESION, $coupon->fresh()->scope);
    }

    public function test_coupon_is_only_found_for_its_own_scope(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);

        $this->assertSame('RENOUV10', Coupon::findValidForScope(' renouv10 ', Coupon::SCOPE_RENEWAL)?->code);
        $this->assertNull(Coupon::findValidForScope('RENOUV10', Coupon::SCOPE_ADHESION));
    }

    public function test_expired_coupon_is_not_found_even_in_its_scope(): void
    {
        Coupon::factory()->forRenewal()->expired()->create(['code' => 'RENOUV10']);

        $this->assertNull(Coupon::findValidForScope('RENOUV10', Coupon::SCOPE_RENEWAL));
    }

    public function test_each_scope_has_its_own_default_coupon(): void
    {
        Coupon::factory()->asDefault()->create(['code' => 'AIDANT2026']);
        Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'RENOUV10']);

        $this->assertSame('AIDANT2026', Coupon::validDefault(Coupon::SCOPE_ADHESION)?->code);
        $this->assertSame('RENOUV10', Coupon::validDefault(Coupon::SCOPE_RENEWAL)?->code);
    }

    public function test_database_refuses_two_default_coupons_for_the_same_scope(): void
    {
        Coupon::factory()->forRenewal()->asDefault()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        Coupon::factory()->forRenewal()->asDefault()->create();
    }

    // ─── Adhesion form ──────────────────────────────────────────────────────────

    public function test_adhesion_form_rejects_a_renewal_coupon(): void
    {
        Coupon::factory()->forRenewal()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);

        $this->getJson(route('forms.adhesion.validate-coupon', ['code' => 'RENOUV10']))
            ->assertOk()
            ->assertJson([
                'valid' => false,
                'message' => "Ce code coupon est réservé au renouvellement d'adhésion : utilisez le lien reçu par email.",
                'is_for_renewal' => true,
            ]);
    }

    public function test_adhesion_form_gives_the_generic_message_for_an_expired_renewal_coupon(): void
    {
        Coupon::factory()->forRenewal()->expired()->create(['code' => 'RENOUV10']);

        $this->getJson(route('forms.adhesion.validate-coupon', ['code' => 'RENOUV10']))
            ->assertOk()
            ->assertJson(['valid' => false, 'message' => 'Ce code coupon est invalide ou expiré.']);
    }

    public function test_adhesion_submission_ignores_a_renewal_coupon(): void
    {
        config(['cawl.membership_fee_cents' => 0]);
        $coupon = Coupon::factory()->forRenewal()->create(['code' => 'RENOUV10', 'discount_cents' => 1000]);

        $this->post(route('forms.adhesion.store'), $this->validAdhesionPayload(['coupon_code' => 'RENOUV10']))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $form = AidantAdhesionForm::sole();
        $this->assertNull($form->coupon_code);
        $this->assertNull($form->coupon_discount_cents);
        $this->assertSame(0, $coupon->completedAdhesions()->count());
    }

    public function test_adhesion_page_never_prefills_the_renewal_default_coupon(): void
    {
        Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'RENOUV10']);

        $this->get(route('forms.adhesion.page'))
            ->assertInertia(fn ($page) => $page->where('defaultCouponCode', null));
    }

    // ─── Admin ──────────────────────────────────────────────────────────────────

    public function test_admin_can_create_a_renewal_coupon(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.coupons.store'), $this->couponPayload(['code' => 'renouv10', 'scope' => 'renewal']))
            ->assertRedirect(route('admin.coupons.index'));

        $coupon = Coupon::sole();
        $this->assertSame('RENOUV10', $coupon->code);
        $this->assertSame(Coupon::SCOPE_RENEWAL, $coupon->scope);
        $this->assertSame(1000, $coupon->discount_cents);
    }

    public function test_admin_must_choose_a_valid_scope(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), $this->couponPayload(['scope' => null]))
            ->assertSessionHasErrors(['scope' => "L'usage du coupon est obligatoire."]);

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), $this->couponPayload(['scope' => 'partenaire']))
            ->assertSessionHasErrors('scope');

        $this->assertSame(0, Coupon::count());
    }

    public function test_setting_a_renewal_default_keeps_the_adhesion_default(): void
    {
        $adhesionDefault = Coupon::factory()->asDefault()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.coupons.store'), $this->couponPayload(['scope' => 'renewal', 'is_default' => true]));

        $this->assertTrue($adhesionDefault->fresh()->is_default);
        $this->assertSame('RENOUV10', Coupon::validDefault(Coupon::SCOPE_RENEWAL)?->code);
    }

    public function test_setting_a_new_default_replaces_the_previous_default_of_the_same_scope(): void
    {
        $previousRenewalDefault = Coupon::factory()->forRenewal()->asDefault()->create();
        $adhesionDefault = Coupon::factory()->asDefault()->create();
        $coupon = Coupon::factory()->forRenewal()->create(['code' => 'RENOUV10']);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('admin.coupons.update', $coupon), $this->couponPayload(['is_default' => true]))
            ->assertRedirect(route('admin.coupons.index'));

        $this->assertFalse($previousRenewalDefault->fresh()->is_default);
        $this->assertTrue($adhesionDefault->fresh()->is_default);
        $this->assertTrue($coupon->fresh()->is_default);
    }

    public function test_default_and_sent_in_email_are_set_independently(): void
    {
        $defaultCoupon = Coupon::factory()->forRenewal()->asDefault()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), $this->couponPayload(['scope' => 'renewal', 'is_sent_in_email' => true]))
            ->assertSessionHasNoErrors();

        $emailCoupon = Coupon::where('code', 'RENOUV10')->sole();
        $this->assertTrue($emailCoupon->is_sent_in_email);
        $this->assertFalse($emailCoupon->is_default);
        $this->assertTrue($defaultCoupon->fresh()->is_default);
        $this->assertFalse($defaultCoupon->fresh()->is_sent_in_email);

        $this->actingAs($admin)->get(route('admin.coupons.edit', $emailCoupon))
            ->assertInertia(fn ($page) => $page->where('coupon.is_sent_in_email', true)->where('coupon.is_default', false));
    }

    public function test_only_one_renewal_coupon_is_sent_in_emails(): void
    {
        $first = Coupon::factory()->forRenewal()->sentInEmail()->create();
        $second = Coupon::factory()->forRenewal()->create(['code' => 'RENOUV10']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->put(route('admin.coupons.update', $second), $this->couponPayload(['is_sent_in_email' => true]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($first->fresh()->is_sent_in_email);
        $this->assertTrue($second->fresh()->is_sent_in_email);

        $this->actingAs($admin)
            ->post(route('admin.coupons.store'), $this->couponPayload(['code' => 'RENOUV15', 'scope' => 'renewal', 'is_sent_in_email' => true]))
            ->assertSessionHasNoErrors();

        $this->assertSame('RENOUV15', Coupon::where('is_sent_in_email', true)->sole()->code);
    }

    public function test_adhesion_coupons_are_never_sent_in_emails(): void
    {
        $admin = User::factory()->admin()->create();
        $payload = $this->couponPayload(['is_sent_in_email' => true]);

        $this->actingAs($admin)->post(route('admin.coupons.store'), $payload)->assertSessionHasNoErrors();
        $coupon = Coupon::sole();
        $this->assertFalse($coupon->is_sent_in_email);

        $this->actingAs($admin)->put(route('admin.coupons.update', $coupon), $payload)->assertSessionHasNoErrors();
        $this->assertFalse($coupon->fresh()->is_sent_in_email);
    }

    public function test_usage_limit_can_no_longer_be_set_and_existing_limits_are_kept(): void
    {
        $limited = Coupon::factory()->create(['code' => 'LIMITE', 'max_uses' => 5]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.coupons.store'), $this->couponPayload(['max_uses' => 3]));
        $this->actingAs($admin)->put(route('admin.coupons.update', $limited), $this->couponPayload(['code' => 'LIMITE', 'max_uses' => 3]));

        $this->assertNull(Coupon::where('code', 'RENOUV10')->sole()->max_uses);
        $this->assertSame(5, $limited->fresh()->max_uses);
    }

    public function test_scope_cannot_be_changed_after_creation(): void
    {
        $adhesionDefault = Coupon::factory()->asDefault()->create();
        $renewalDefault = Coupon::factory()->forRenewal()->asDefault()->create(['code' => 'RENOUV10']);

        $this->actingAs(User::factory()->admin()->create())
            ->put(route('admin.coupons.update', $renewalDefault), $this->couponPayload([
                'scope' => Coupon::SCOPE_ADHESION,
                'is_default' => true,
                'discount_euros' => '12.00',
            ]))
            ->assertRedirect(route('admin.coupons.index'))
            ->assertSessionHasNoErrors();

        $renewalDefault->refresh();

        $this->assertSame(Coupon::SCOPE_RENEWAL, $renewalDefault->scope);
        $this->assertSame(1200, $renewalDefault->discount_cents);
        $this->assertTrue($renewalDefault->is_default);
        $this->assertTrue($adhesionDefault->fresh()->is_default);
    }

    public function test_admin_list_and_edit_expose_the_scope(): void
    {
        $admin = User::factory()->admin()->create();
        $coupon = Coupon::factory()->forRenewal()->create();

        $this->actingAs($admin)->get(route('admin.coupons.index'))
            ->assertInertia(fn ($page) => $page->where('coupons.data.0.scope', 'renewal'));

        $this->actingAs($admin)->get(route('admin.coupons.edit', $coupon))
            ->assertInertia(fn ($page) => $page->where('coupon.scope', 'renewal'));
    }

    // ─── Helpers ────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function couponPayload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'RENOUV10',
            'scope' => 'adhesion',
            'description' => 'Renouvellement 2027',
            'discount_euros' => '10.00',
            'expires_at' => null,
            'is_active' => true,
            'is_default' => false,
            'is_sent_in_email' => false,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validAdhesionPayload(array $overrides = []): array
    {
        return array_merge([
            'declaration_honneur' => true,
            'consents_rgpd' => true,
            'aidants' => [[
                'nom' => 'Dupont',
                'prenom' => 'Marie',
                'email' => 'marie@exemple.fr',
                'departement' => '75',
                'aidant_type' => 'parent_handicap',
            ]],
            'aides' => [[
                'aide_tranche_age' => 'moins_18',
            ]],
        ], $overrides);
    }
}
