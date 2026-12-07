<?php

declare(strict_types=1);

namespace App\Services\Apollo;

use App\Models\User;

/**
 * Monta o corpo do contato Apollo a partir do cadastro do Xvision.
 *
 * Whitelist explícita: senha, token de reCAPTCHA, form_token e honeypot
 * jamais entram no payload. Campos personalizados vazios não são enviados e
 * os textos vão exatamente como gravados no cadastro.
 */
final class LeadPayloadFactory
{
    /**
     * @return array<string, mixed>
     */
    public function make(User $user): array
    {
        $scoring = LeadScoring::for($user);

        $payload = array_filter([
            'first_name' => $this->firstName($user->name),
            'last_name' => $this->lastName($user->name),
            'email' => $user->email,
            'mobile_phone' => $this->mobilePhone($user),
            'organization_name' => $user->company_name ?: null,
            'title' => $user->cargo ?: null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $fields = array_filter([
            'form_source' => $user->form_source,
            'import_experience' => $user->import_experience,
            'import_volume' => $user->import_volume,
            'decision_role' => $user->decision_role,
            'terms_accepted_at' => $user->terms_accepted_at?->format('Y-m-d H:i:s'),
            'feira' => $user->feira,
            'utm_source' => $user->utm_source,
            'utm_medium' => $user->utm_medium,
            'utm_campaign' => $user->utm_campaign,
            'utm_content' => $user->utm_content,
            'utm_term' => $user->utm_term,
            'gclid' => $user->gclid,
            'fbclid' => $user->fbclid,
            'msclkid' => $user->msclkid,
            'score' => (string) $scoring['score'],
            'faixa' => $scoring['faixa'],
        ], static fn ($value): bool => $value !== null && $value !== '');

        $customFields = [];

        foreach ($fields as $key => $value) {
            $fieldId = (string) config("apollo.custom_fields.{$key}", '');

            if ($fieldId !== '') {
                $customFields[$fieldId] = (string) $value;
            }
        }

        if ($customFields !== []) {
            $payload['typed_custom_fields'] = $customFields;
        }

        return $payload;
    }

    private function firstName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        return $parts[0] ?? '';
    }

    private function lastName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        array_shift($parts);

        return trim(implode(' ', $parts));
    }

    private function mobilePhone(User $user): ?string
    {
        $countryCode = trim((string) $user->phone_country_code);
        $digits = preg_replace('/\D/', '', (string) $user->phone) ?? '';

        if ($countryCode === '' || $digits === '') {
            return null;
        }

        return $countryCode.$digits;
    }
}
