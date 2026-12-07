<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\ExternalRegistrationLog;
use App\Models\User;
use App\Services\RecaptchaVerifier;
use App\Support\EmbedToken;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Validates a submission of the public registration form.
 *
 * `authorize()` is the perimeter: an unknown origin, a missing/expired form
 * token or a filled honeypot never reaches the validation layer.
 */
class ExternalRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->originIsAllowed()) {
            return false;
        }

        if (! $this->refererPathIsAllowed()) {
            return false;
        }

        if ($this->filled('honeypot')) {
            return false;
        }

        if (! EmbedToken::isValid($this->string('form_token')->toString())) {
            return false;
        }

        return app(RecaptchaVerifier::class)
            ->verify($this->input('g_recaptcha'), 'embed')
            ->passed;
    }

    /**
     * Every refusal leaves a trace: the audit table is how abuse is found
     * later ("this address was rejected 400 times from one IP").
     */
    protected function failedAuthorization(): void
    {
        ExternalRegistrationLog::record(
            (string) $this->input('email', ''),
            ExternalRegistrationLog::OUTCOME_REJECTED,
            $this->rejectionReason(),
        );

        throw new AuthorizationException('Não foi possível processar o cadastro a partir deste endereço.');
    }

    private function rejectionReason(): string
    {
        if (! $this->originIsAllowed()) {
            return 'origin';
        }

        if (! $this->refererPathIsAllowed()) {
            return 'referer_path';
        }

        if ($this->filled('honeypot')) {
            return 'honeypot';
        }

        if (! EmbedToken::isValid($this->string('form_token')->toString())) {
            return 'form_token';
        }

        return 'recaptcha';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'lowercase', 'email:rfc,dns', 'max:255', 'not_regex:/\s/'],
            'password' => ['required', 'confirmed', 'max:64', Password::min(8)],
            'phone' => ['required', 'string', 'max:30', 'regex:/^[\d\s()+\-]{8,30}$/'],
            'phone_country_code' => ['required', 'string', 'max:8', 'regex:/^\+\d{1,4}$/'],
            'company_name' => [
                'required', 'string', 'min:2', 'max:120', 'not_regex:/[0-9]/', 'not_regex:/@/',
            ],
            'cargo' => ['required', 'string', 'min:2', 'max:120'],
            'import_experience' => ['required', 'string', Rule::in(User::getImportExperienceOptions())],
            'import_volume' => ['required', 'string', Rule::in(User::getImportVolumeOptions())],
            'decision_role' => ['required', 'string', Rule::in(User::getDecisionRoleOptions())],
            'terms' => ['required', 'accepted'],
            'form_token' => ['required', 'string', 'max:200'],
            'honeypot' => ['nullable', 'prohibited'],
            'form_source' => ['nullable', 'string', Rule::in(['system', 'events'])],
            'feira' => ['nullable', 'string', 'max:150', 'required_if:form_source,events'],
            'utm_source' => ['nullable', 'string', 'max:255'],
            'utm_medium' => ['nullable', 'string', 'max:255'],
            'utm_campaign' => ['nullable', 'string', 'max:255'],
            'utm_content' => ['nullable', 'string', 'max:255'],
            'utm_term' => ['nullable', 'string', 'max:255'],
            'gclid' => ['nullable', 'string', 'max:255'],
            'fbclid' => ['nullable', 'string', 'max:255'],
            'msclkid' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'company_name.not_regex' => __('The company name cannot contain numbers or email addresses.'),
            'email.email' => __('Enter a valid corporate email.'),
            'phone.regex' => __('Enter a valid phone number.'),
            'phone_country_code.regex' => __('Enter a valid country code.'),
            'terms.accepted' => __('You must accept the Privacy Policy and authorize contact by email and WhatsApp.'),
            'feira.required_if' => __('Tell us which trade show you attended.'),
        ];
    }

    /**
     * The browser sends `Origin` on every POST (same-origin included). When a
     * client strips it we fall back to `Referer`; when both are gone the
     * request is not coming from the form page and is refused.
     *
     * Configured origins accept wildcards on the host ("https://*.xpice.pt"
     * covers every subdomain, never the apex itself), so one entry can protect
     * a whole family of landing pages.
     */
    private function originIsAllowed(): bool
    {
        $host = $this->originHost();

        if ($host === null) {
            return false;
        }

        foreach ((array) config('embed.allowed_origins', []) as $pattern) {
            if ($this->hostMatches($host, (string) $pattern)) {
                return true;
            }
        }

        // Same-origin is always legitimate: the form runs on our own domain.
        return strtolower($host) === strtolower($this->host());
    }

    /**
     * When the browser exposes the page path (Referer), each form_source must
     * come from its own landing: system → /system, events → /events.
     * Origin has no path, so a missing Referer falls back to host-only checks.
     */
    private function refererPathIsAllowed(): bool
    {
        $formSource = trim((string) $this->input('form_source', ''));

        if ($formSource === '') {
            return true;
        }

        $allowed = (array) config("embed.allowed_paths.{$formSource}", []);

        if ($allowed === []) {
            return true;
        }

        $referer = $this->headers->get('Referer');

        if (! is_string($referer) || $referer === '' || $referer === 'null') {
            return true;
        }

        $path = parse_url($referer, PHP_URL_PATH);

        if (! is_string($path) || $path === '') {
            return true;
        }

        $path = rtrim($path, '/');

        foreach ($allowed as $allowedPath) {
            $normalized = rtrim((string) $allowedPath, '/');

            if ($path === $normalized || str_starts_with($path, $normalized.'/')) {
                return true;
            }
        }

        return false;
    }

    private function originHost(): ?string
    {
        foreach (['Origin', 'Referer'] as $header) {
            $value = $this->headers->get($header);

            if (! is_string($value) || $value === '' || $value === 'null') {
                continue;
            }

            $host = parse_url($value, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                return strtolower($host);
            }
        }

        return null;
    }

    private function hostMatches(string $host, string $pattern): bool
    {
        $expected = strtolower((string) (parse_url($pattern, PHP_URL_HOST) ?: trim($pattern)));

        if ($expected === '') {
            return false;
        }

        if ($host === $expected) {
            return true;
        }

        if (str_starts_with($expected, '*.')) {
            $suffix = substr($expected, 1);

            return str_ends_with($host, $suffix) && strlen($host) > strlen($suffix);
        }

        return false;
    }
}
