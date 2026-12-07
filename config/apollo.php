<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Apollo.io — envio de leads do cadastro
    |--------------------------------------------------------------------------
    |
    | A chave só vive no .env do servidor (APOLLO_API_KEY), nunca no código
    | nem no repositório. Escopo da chave: buscar/criar/atualizar contatos e
    | incluir contatos em sequências.
    |
    */

    'api_key' => env('APOLLO_API_KEY'),

    'base_url' => env('APOLLO_BASE_URL', 'https://api.apollo.io/api/v1'),

    // Caixa de envio das sequências. Vazia enquanto o Apollo não informar o
    // ID: nesse caso a inclusão na sequência é pulada e registrada em log.
    'send_email_from_email_account_id' => env('APOLLO_SEND_EMAIL_FROM_EMAIL_ACCOUNT_ID'),

    'sequences' => [
        // form_source = events → pós-feira
        'post_fair' => '6ac62b47ca60cf00144e56c7',
        // form_source = system → Etapa 1 · Boas-vindas (todas as faixas)
        'welcome' => '6ac64cdab1959b0010c93829',
        // form_source = system + faixa A/B → Inbound Site
        'inbound_a' => '6ac62675ac7b830014042289',
        'inbound_b' => '6ac62686b1e70a000c131146',
    ],

    // IDs dos campos personalizados de contato na conta Apollo. Ao usar no
    // typed_custom_fields, a chave é apenas o id (sem o prefixo "contact.").
    'custom_fields' => [
        'form_source' => '6b138e8f55aeef001c91c062',
        'import_experience' => '6b138e974b857f0014d53521',
        'import_volume' => '6b138ea1489f6b00183da58d',
        'decision_role' => '6b138ea84dc4fb001834e5b2',
        'terms_accepted_at' => '6b138ec71656c6001471146d',
        'feira' => '6ac6452a1cd707001c385ef1',
        'utm_source' => '6b138efa00b6a5000c155eaf',
        'utm_medium' => '6b138f036cc5df0014871265',
        'utm_campaign' => '6b1390707ca31200187771a4',
        'utm_content' => '6b138f11eecbe3001459458b',
        'utm_term' => '6b138f3ceecbe3001459485d',
        'gclid' => '6b138f4400b6a5000c156044',
        'fbclid' => '6b138f4b00b6a5000c15606a',
        'msclkid' => '6b138f515b6925001c2009b4',
        'score' => '6b139187ce8f2200209ca8b2',
        'faixa' => '6b139177d3726a000c950962',
    ],
];
