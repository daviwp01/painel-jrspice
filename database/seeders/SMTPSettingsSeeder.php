<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Setting;

class SMTPSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * As credenciais vêm do .env (BREVO_SMTP_KEY etc.) — nunca gravar
     * segredos neste arquivo (o GitHub bloqueia push com segredos).
     */
    public function run(): void
    {
        $settings = [
            'mail_mailer' => 'smtp',
            'mail_host' => env('BREVO_SMTP_HOST', 'smtp-relay.brevo.com'),
            'mail_port' => env('BREVO_SMTP_PORT', '2525'),
            'mail_username' => env('BREVO_SMTP_USERNAME', ''),
            'mail_password' => env('BREVO_SMTP_KEY', ''),
            'mail_encryption' => 'tls',
            'mail_from_address' => env('BREVO_MAIL_FROM', ''),
            'mail_from_name' => env('BREVO_MAIL_FROM_NAME', 'Xpice Analytics'),
        ];

        foreach ($settings as $key => $value) {
            if ($value !== '' && $value !== null) {
                Setting::set($key, $value);
            }
        }
    }
}
