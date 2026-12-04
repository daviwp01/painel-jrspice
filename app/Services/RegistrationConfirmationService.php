<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\ConfirmRegistration;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Sends the signed confirmation link that activates a freshly registered
 * account. A delivery failure is logged instead of thrown: the account was
 * already created, so aborting the request would leave the user with a
 * duplicate-email error on retry.
 */
final class RegistrationConfirmationService
{
    private const LINK_TTL_DAYS = 7;

    public function send(User $user): void
    {
        $url = URL::temporarySignedRoute('auth.confirm', now()->addDays(self::LINK_TTL_DAYS), [
            'id' => $user->id,
            'hash' => sha1((string) $user->email),
        ]);

        try {
            Mail::to($user->email)->send(new ConfirmRegistration($user, $url));
        } catch (\Throwable $exception) {
            Log::error('registration.confirmation_email_failed', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
