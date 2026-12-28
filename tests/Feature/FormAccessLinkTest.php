<?php

namespace Tests\Feature;

use App\Models\FormSubmission;
use App\Notifications\FormAccessLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class FormAccessLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_email_uses_the_site_design_and_its_link_works_once(): void
    {
        FormSubmission::factory()->create(['email' => 'marie@exemple.fr']);

        $this->post(route('forms.access.send'), ['email' => 'marie@exemple.fr'])->assertSessionHasNoErrors();

        Notification::assertSentOnDemandTimes(FormAccessLinkNotification::class, 1);
        Notification::assertSentOnDemand(
            FormAccessLinkNotification::class,
            function (FormAccessLinkNotification $email, array $channels, AnonymousNotifiable $notifiable): bool {
                $mail = $email->toMail($notifiable);
                $html = (string) $mail->render();

                $this->assertSame('marie@exemple.fr', $notifiable->routes['mail']);
                $this->assertSame('Accédez à vos formulaires SNA', $mail->subject);
                $this->assertStringContainsString('favicon-96x96.png', $html);
                $this->assertStringContainsString('1 heure', $html);
                $this->assertStringContainsString('Bien cordialement,<br>Syndicat National des Aidants', $html);
                $this->assertStringNotContainsString('All rights reserved', $html);

                preg_match('/href="([^"]+)" class="cta-button"/', $html, $matches);
                $link = html_entity_decode($matches[1]);
                $this->get($link)->assertOk()->assertInertia(fn ($page) => $page->component('forms/my-submissions')->has('submissions', 1));
                $this->get($link)->assertRedirect(route('forms.access.request'));

                return true;
            },
        );
    }

    public function test_an_address_without_forms_receives_nothing(): void
    {
        $this->post(route('forms.access.send'), ['email' => 'inconnu@exemple.fr'])->assertSessionHasNoErrors();

        Notification::assertNothingSent();
    }
}
