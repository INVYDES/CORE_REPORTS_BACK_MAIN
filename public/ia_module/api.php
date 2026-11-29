<?php

declare(strict_types=1);

/**
 * Punto de entrada público web para /ia_module/api.php.
 * Delega al módulo desacoplado fuera del docroot (IONOS) o relativo en desarrollo local.
 */
$candidates = [
    dirname(__DIR__, 2) . '/core-reports-api/ia_module/api.php',
    dirname(__DIR__, 2) . '/ia_module/api.php',
    dirname(__DIR__) . '/ia_module/api.php',
];

foreach ($candidates as $target) {
    if (is_file($target)) {
        require $target;
        exit;
    }
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'ia_activa' => false, 'message' => 'Módulo IA no instalado.']);

