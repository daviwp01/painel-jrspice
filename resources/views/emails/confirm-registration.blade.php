@component('mail::message')
# {{ __('Confirm your registration') }}

{{ __('Hello') }}, {{ trim(explode(' ', str_replace(',', ' ', $user->name))[0]) }}

{{ __('Welcome! One last step: confirm your email address to activate your account and enable sign-in.') }}

<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #f8fafc; border-radius: 12px; border: 1px solid #e2e8f0; margin: 25px 0;">
    <tr>
        <td style="padding: 20px;">
            <p style="margin: 0; font-size: 11px; color: #64748b; font-weight: bold; text-transform: uppercase; letter-spacing: 0.05em;">{{ __('Registered email') }}</p>
            <p style="margin: 0; font-size: 16px; color: #1e293b; font-weight: 800; margin-top: 4px;">{{ $user->email }}</p>
        </td>
    </tr>
</table>

{{ __('This confirmation link expires in 7 days. If you did not create this account, you can safely ignore this email.') }}

@component('mail::button', ['url' => $activationUrl])
{{ __('Confirm Registration') }}
@endcomponent

{{ __('Regards') }},<br>
{{ config('app.name') }}
@endcomponent
