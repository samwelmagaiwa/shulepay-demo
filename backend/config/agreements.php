<?php

return [
    // Bump when the wording in AgreementContract changes. Every signed agreement keeps the
    // exact text it was signed under, so old agreements are never rewritten.
    'version' => '2026-12-v1',

    // Who the school is contracting with. Fill these in .env before going live.
    'provider' => [
        'name' => env('AGREEMENT_PROVIDER_NAME', 'nexoryaTECH'),
        'product' => 'ShulePay',
        'address' => env('AGREEMENT_PROVIDER_ADDRESS', 'Tanzania'),
        'phone' => env('AGREEMENT_PROVIDER_PHONE', ''),
        'email' => env('AGREEMENT_PROVIDER_EMAIL', ''),
        'tin' => env('AGREEMENT_PROVIDER_TIN', ''),
    ],

    // Days the school has to pay after the agreement is accepted.
    'payment_due_days' => (int) env('AGREEMENT_PAYMENT_DUE_DAYS', 7),

    // A subscription cannot be activated until the school's agreement has been accepted.
    // The superadmin can still override for a school that predates agreements (audited).
    'required_for_activation' => (bool) env('AGREEMENT_REQUIRED', true),

    // Billing periods offered on the agreement page.
    'months' => [1, 3, 6, 12],
];
