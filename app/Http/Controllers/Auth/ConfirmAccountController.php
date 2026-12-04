<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Guest-reachable target of the signed link inside the confirmation email.
 * Signature (middleware) proves the URL was minted by us; the sha1 binds it
 * to the registered address. Activating is idempotent so a double click
 * still lands on the same friendly login message.
 */
class ConfirmAccountController extends Controller
{
    public function __invoke(Request $request, string $id, string $hash): RedirectResponse
    {
        $user = User::find($id);

        if (! $user || ! hash_equals(sha1((string) $user->email), $hash)) {
            return redirect()
                ->route('login')
                ->with('status', __('This confirmation link is invalid or has expired.'));
        }

        if (! $user->is_active) {
            $user->forceFill([
                'is_active' => true,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->saveQuietly();
        }

        return redirect()
            ->route('login')
            ->with('status', __('Email confirmed! You can now sign in.'));
    }
}
