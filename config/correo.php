<?php

return [
    // Activa por defecto: nadie entra al panel sin confirmar su correo. Antes el
    // valor por defecto era false y, como la variable no estaba en el .env de
    // producción, la verificación nunca se pedía. Solo se apaga con
    // CORREO_VERIFICACION_OBLIGATORIA=false.
    'verificacion_obligatoria' => (bool) env('CORREO_VERIFICACION_OBLIGATORIA', true),

    // Categorias de correo permitidas. Categorias: verificacion, recuperacion,
    // licencia, pago, bienvenida, notificacion, reporte.
    'tipos_habilitados' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORREO_TIPOS_HABILITADOS', 'verificacion,recuperacion,licencia,pago')),
    ))),

    'codigo_expiracion_minutos' => (int) env('CORREO_CODIGO_EXPIRACION_MINUTOS', 20),

    'reenvio_segundos' => (int) env('CORREO_REENVIO_SEGUNDOS', 60),

    'max_intentos_codigo' => (int) env('CORREO_MAX_INTENTOS_CODIGO', 5),

    'recordatorios_dias' => [7, 3, 1],

    'frontend_url' => rtrim((string) (env('FRONTEND_URL') ?: env('APP_URL', 'http://localhost')), '/'),

    'logo_url' => env('CORREO_LOGO_URL'),
];
