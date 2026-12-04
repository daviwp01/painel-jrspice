<?php

namespace Tests\Feature\Auth;

use App\Mail\ConfirmRegistration;
use App\Models\User;
use App\Services\RegistrationConfirmationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class RegistrationConfirmationTest extends TestCase
{
    use RefreshDatabase;

    private function registrationPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test User',
            'email' => 'newuser@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'phone' => '11999999999',
            'phone_country_code' => '+55',
            'company_name' => 'Example Corp',
            'cargo' => 'Manager',
            'import_experience' => 'Estamos avaliando começar',
            'import_volume' => 'Ainda não sei',
            'decision_role' => 'Outro',
            'terms' => '1',
        ], $overrides);
    }

    private function makePendingUser(string $email = 'newuser@example.com'): User
    {
        return User::factory()->create([
            'email' => $email,
            'is_active' => false,
        ]);
    }

    private function confirmationUrl(User $user): string
    {
        return URL::temporarySignedRoute('auth.confirm', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);
    }

    public function test_confirmation_link_activates_account_and_shows_login_message(): void
    {
        $user = $this->makePendingUser();

        $response = $this->get($this->confirmationUrl($user));

        $response->assertRedirect(route('login', absolute: false));
        $response->assertSessionHas('status', __('Email confirmed! You can now sign in.'));

        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_confirmation_is_idempotent(): void
    {
        $user = $this->makePendingUser();
        $url = $this->confirmationUrl($user);

        $this->get($url)->assertRedirect(route('login', absolute: false));
        $this->get($url)
            ->assertRedirect(route('login', absolute: false))
            ->assertSessionHas('status', __('Email confirmed! You can now sign in.'));

        $this->assertTrue($user->fresh()->is_active);
    }

    public function test_invalid_hash_redirects_to_login_with_error_and_keeps_account_inactive(): void
    {
        $user = $this->makePendingUser();

        $url = URL::temporarySignedRoute('auth.confirm', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1('wrong@example.com'),
        ]);

        $this->get($url)
            ->assertRedirect(route('login', absolute: false))
            ->assertSessionHas('status', __('This confirmation link is invalid or has expired.'));

        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_unsigned_confirmation_url_is_rejected(): void
    {
        $user = $this->makePendingUser();

        $this->get(route('auth.confirm', ['id' => $user->id, 'hash' => sha1($user->email)]))
            ->assertForbidden();

        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_expired_confirmation_url_is_rejected(): void
    {
        $user = $this->makePendingUser();

        $url = URL::temporarySignedRoute('auth.confirm', now()->subMinute(), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->get($url)->assertForbidden();

        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_login_is_blocked_until_email_is_confirmed(): void
    {
        $this->makePendingUser();

        $this->post('/login', [
            'email' => 'newuser@example.com',
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_login_works_after_confirmation(): void
    {
        $user = $this->makePendingUser();

        $this->get($this->confirmationUrl($user))->assertRedirect(route('login', absolute: false));

        $this->post('/login', [
            'email' => 'newuser@example.com',
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_existing_active_user_keeps_login_working(): void
    {
        $user = User::factory()->create([
            'email' => 'veteran@example.com',
            'is_active' => true,
        ]);

        $this->post('/login', [
            'email' => 'veteran@example.com',
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_confirmation_email_contains_the_signed_link(): void
    {
        Mail::fake();

        $user = $this->makePendingUser();
        app(RegistrationConfirmationService::class)->send($user);

        Mail::assertSent(ConfirmRegistration::class, function (ConfirmRegistration $mail) use ($user): bool {
            $this->assertTrue($mail->hasTo($user->email));
            $this->assertStringContainsString('confirm-account/'.$user->id.'/', $mail->activationUrl);

            return true;
        });
    }
}
