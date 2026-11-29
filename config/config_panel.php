<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Credenciales de acceso inicial de un solo uso (Setup)
    |--------------------------------------------------------------------------
    |
    | Solo se aceptan cuando aún no existe ningún usuario permanente del panel
    | de configuraciones y el acceso inicial no ha sido consumido. Al completar
    | la creación del usuario y contraseña definitivos, este acceso queda
    | invalidado de forma permanente.
    |
    */
    'setup_user' => env('CONFIG_PANEL_SETUP_USER', 'config_inicial'),
    'setup_password' => env('CONFIG_PANEL_SETUP_PASSWORD', 'CoreSetup#2026!'),

    // Duración de sesión del panel de configuraciones (en minutos).
    'token_ttl_minutes' => (int) env('CONFIG_PANEL_TOKEN_TTL', 480),

    // Duración del token temporal tras iniciar con el usuario de un solo uso.
    'setup_token_ttl_minutes' => (int) env('CONFIG_PANEL_SETUP_TOKEN_TTL', 15),
];

