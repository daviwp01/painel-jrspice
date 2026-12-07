<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Requests\ExternalRegisterRequest;
use App\Jobs\SendLeadToApolloJob;
use App\Models\ExternalRegistrationLog;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Creates accounts coming from the public registration form.
 *
 * The endpoint is anonymous, so everything here assumes hostile input: the
 * e-mail is normalised, the response never reveals whether an account already
 * exists (anti-enumeration) and every outcome is written to the audit trail.
 */
final class ExternalRegistrationService
{
    /**
     * @return array{status: int, message: string}
     */
    public function register(ExternalRegisterRequest $request): array
    {
        $email = Str::lower(trim($request->string('email')->toString()));
        $requiresActivation = (bool) Setting::get('registration_requires_activation', true);

        if (User::query()->where('email', $email)->exists()) {
            ExternalRegistrationLog::record($email, ExternalRegistrationLog::OUTCOME_DUPLICATE);

            return $this->answer($requiresActivation);
        }

        try {
            $user = DB::transaction(fn (): User => $this->createUser($request, $email, $requiresActivation));
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                ExternalRegistrationLog::record($email, ExternalRegistrationLog::OUTCOME_DUPLICATE);

                return $this->answer($requiresActivation);
            }

            Log::error('external_register.persist_failed', [
                'email' => $email,
                'code' => $e->getCode(),
                'error' => $e->getMessage(),
            ]);
            ExternalRegistrationLog::record($email, ExternalRegistrationLog::OUTCOME_FAILED, 'persist');

            return [
                'status' => 500,
                'message' => __('Registration could not be completed. Please try again.'),
            ];
        }

        event(new Registered($user));

        if (! $user->is_active) {
            app(RegistrationConfirmationService::class)->send($user);
        }

        ExternalRegistrationLog::record($email, ExternalRegistrationLog::OUTCOME_CREATED, null, $user->id);

        SendLeadToApolloJob::dispatch($user->id);

        return $this->answer($requiresActivation);
    }

    private function createUser(ExternalRegisterRequest $request, string $email, bool $requiresActivation): User
    {
        return User::create([
            'name' => Str::squish($request->string('name')->toString()),
            'email' => $email,
            'password' => $request->string('password')->toString(),
            'phone' => Str::squish($request->string('phone')->toString()),
            'phone_country_code' => Str::squish($request->string('phone_country_code')->toString()),
            'company_name' => Str::squish($request->string('company_name')->toString()),
            'cargo' => Str::squish($request->string('cargo')->toString()),
            'import_experience' => $request->string('import_experience')->toString(),
            'import_volume' => $request->string('import_volume')->toString(),
            'decision_role' => $request->string('decision_role')->toString(),
            'feira' => filled($request->input('feira')) ? trim((string) $request->input('feira')) : null,
            'is_active' => ! $requiresActivation,
            'allowed_pages' => array_values((array) Setting::get('default_allowed_pages', [])),
            'registered_via_external_form' => true,
            'form_source' => $request->input('form_source') ?: 'system',
            'utm_source' => $this->utm($request, 'utm_source'),
            'utm_medium' => $this->utm($request, 'utm_medium'),
            'utm_campaign' => $this->utm($request, 'utm_campaign'),
            'utm_content' => $this->utm($request, 'utm_content'),
            'utm_term' => $this->utm($request, 'utm_term'),
            'gclid' => $this->utm($request, 'gclid'),
            'fbclid' => $this->utm($request, 'fbclid'),
            'msclkid' => $this->utm($request, 'msclkid'),
            'terms_accepted_at' => now(),
            // Absolute guarantee: a public form can never mint a master.
            'is_master' => false,
        ]);
    }

    private function utm(ExternalRegisterRequest $request, string $key): ?string
    {
        $value = trim((string) $request->input($key, ''));

        return $value === '' ? null : mb_substr($value, 0, 255);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = $e->getMessage();

        return $sqlState === '23000'
            || $driverCode === 1062
            || str_contains($message, 'Duplicate entry')
            || str_contains($message, 'UNIQUE constraint failed');
    }

    /**
     * Identical body for "created" and "already existed", so the endpoint
     * cannot be used to probe which addresses have an account.
     *
     * @return array{status: int, message: string}
     */
    private function answer(bool $requiresActivation): array
    {
        $message = $requiresActivation
            ? __('Registration received successfully! Check your email to confirm your account, then log in.')
            : __('Registration received successfully! Log in with the email and password you provided.');

        return [
            'status' => 201,
            'message' => $message,
        ];
    }
}
