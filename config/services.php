<?php

return [

    // ── Mercado Pago ──────────────────────────────────────────────────────
    'mercadopago' => [
        'token' => env('MERCADOPAGO_ACCESS_TOKEN'),
        'public_key' => env('MERCADOPAGO_PUBLIC_KEY'),
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        'modo' => env('MERCADOPAGO_MODO', 'produccion'),
        'use_checkout_bricks' => filter_var(env('USE_CHECKOUT_BRICKS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // ── Frontend (back_urls de la pasarela) ──────────────────────────────
    'frontend' => [
        'url' => env('FRONTEND_URL', 'http://localhost:5173'),
    ],

    // ── Cuenta de plataforma (Seeder) ────────────────────────────────────
    'super_admin' => [
        'email' => env('SUPER_ADMIN_EMAIL'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

];
