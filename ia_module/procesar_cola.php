<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/GeminiClient.php';

if (! function_exists('ia_obtener_especialidades_dependencia')) {
    /**
     * @return array<int, string>
     */
    function ia_obtener_especialidades_dependencia(PDO $pdo, int $depId): array
    {
        try {
            $stmt = $pdo->prepare('SELECT categorias_servicio FROM dependencias WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $depId]);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return array_values(array_filter(array_map('strval', $decoded)));
                }
            }
        } catch (Throwable) {
            // fallback vacío
        }

        return [];
    }
}

if (! function_exists('ia_obtener_cierres_recientes')) {
    /**
     * Obtiene los últimos 3-5 cierres del mismo equipo o área dentro de la ventana de reincidencia.
     *
     * @return array<int, array<string, mixed>>
     */
    function ia_obtener_cierres_recientes(
        PDO $pdo,
        int $depId,
        string $tipoOrigen,
        int $actualId,
        ?int $equipoId,
        ?int $areaId,
        int $diasVentana
    ): array {
        $desde = date('Y-m-d H:i:s', time() - ($diasVentana * 86400));
        $resultados = [];

        try {
            if ($tipoOrigen === 'ticket') {
                $conds = ['t.dependencia_id = :dep', 't.id <> :actual', "t.estatus IN ('resuelto','cerrado')", 't.deleted_at IS NULL', 't.updated_at >= :desde'];
                $params = [':dep' => $depId, ':actual' => $actualId, ':desde' => $desde];
                if ($equipoId !== null && $equipoId > 0) {
                    $conds[] = 't.equipo_id = :eq';
                    $params[':eq'] = $equipoId;
                } elseif ($areaId !== null && $areaId > 0) {
                    $conds[] = 't.area_id = :ar';
                    $params[':ar'] = $areaId;
                } else {
                    return [];
                }

                $sql = 'SELECT t.id, t.folio, t.asunto, t.descripcion, t.updated_at AS fecha_cierre,
                               a.nombre AS area_nombre, e.nombre AS equipo_nombre,
                               (SELECT r.desarrollo FROM reportes r WHERE r.ticket_id = t.id AND r.deleted_at IS NULL ORDER BY r.id DESC LIMIT 1) AS nota_cierre
                        FROM tickets t
                        LEFT JOIN areas a ON a.id = t.area_id
                        LEFT JOIN equipos e ON e.id = t.equipo_id
                        WHERE ' . implode(' AND ', $conds) . '
                        ORDER BY t.updated_at DESC
                        LIMIT 5';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $resultados = $stmt->fetchAll() ?: [];
            } else {
                $conds = ['s.dependencia_id = :dep', 's.id <> :actual', "s.estatus = 'realizado'", 's.deleted_at IS NULL', 's.updated_at >= :desde'];
                $params = [':dep' => $depId, ':actual' => $actualId, ':desde' => $desde];
                if ($equipoId !== null && $equipoId > 0) {
                    $conds[] = 's.equipo_id = :eq';
                    $params[':eq'] = $equipoId;
                } elseif ($areaId !== null && $areaId > 0) {
                    $conds[] = 's.area_id = :ar';
                    $params[':ar'] = $areaId;
                } else {
                    return [];
                }

                $sql = 'SELECT s.id, s.folio, s.asunto, s.descripcion, s.updated_at AS fecha_cierre,
                               a.nombre AS area_nombre, e.nombre AS equipo_nombre,
                               (SELECT r.desarrollo FROM reportes r WHERE r.servicio_id = s.id AND r.deleted_at IS NULL ORDER BY r.id DESC LIMIT 1) AS nota_cierre
                        FROM servicios s
                        LEFT JOIN areas a ON a.id = s.area_id
                        LEFT JOIN equipos e ON e.id = s.equipo_id
                        WHERE ' . implode(' AND ', $conds) . '
                        ORDER BY s.updated_at DESC
                        LIMIT 5';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $resultados = $stmt->fetchAll() ?: [];
            }
        } catch (Throwable) {
            return [];
        }

        // Recortar texto para ahorrar tokens
        return array_map(static function (array $row): array {
            $nota = (string) ($row['nota_cierre'] ?? '');
            $nota = preg_replace('/<!--CORE_META:[\s\S]*?-->/', '', $nota) ?? $nota;

            return [
                'id' => (int) $row['id'],
                'folio' => (string) ($row['folio'] ?? ''),
                'asunto' => mb_substr((string) ($row['asunto'] ?? ''), 0, 140),
                'area' => (string) ($row['area_nombre'] ?? ''),
                'equipo' => (string) ($row['equipo_nombre'] ?? ''),
                'fecha_cierre' => (string) ($row['fecha_cierre'] ?? ''),
                'nota_cierre' => mb_substr(trim($nota), 0, 350),
            ];
        }, $resultados);
    }
}

if (! function_exists('ia_calcular_tiempo_resolucion_min')) {
    /**
     * @param  array<string, mixed>  $payload
     */
    function ia_calcular_tiempo_resolucion_min(PDO $pdo, string $tipoOrigen, int $ticketId, array $payload): ?int
    {
        if (isset($payload['minutos_trabajados']) && is_numeric($payload['minutos_trabajados'])) {
            $m = (int) $payload['minutos_trabajados'];
            if ($m > 0) {
                return $m;
            }
        }

        try {
            if ($tipoOrigen === 'ticket') {
                $stmt = $pdo->prepare('SELECT fecha_solicitud, fecha_atencion, updated_at FROM tickets WHERE id = :id LIMIT 1');
                $stmt->execute([':id' => $ticketId]);
                $row = $stmt->fetch();
                if (is_array($row) && ! empty($row['fecha_solicitud'])) {
                    $ini = strtotime((string) $row['fecha_solicitud']);
                    $fin = strtotime((string) ($row['fecha_atencion'] ?: $row['updated_at'] ?: 'now'));
                    if ($ini && $fin && $fin >= $ini) {
                        return max(1, (int) round(($fin - $ini) / 60));
                    }
                }
            } else {
                $stmt = $pdo->prepare('SELECT minutos_trabajados, fecha_inicio, fecha_fin FROM reportes WHERE servicio_id = :id AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
                $stmt->execute([':id' => $ticketId]);
                $row = $stmt->fetch();
                if (is_array($row)) {
                    if (! empty($row['minutos_trabajados'])) {
                        return max(1, (int) $row['minutos_trabajados']);
                    }
                    if (! empty($row['fecha_inicio']) && ! empty($row['fecha_fin'])) {
                        $ini = strtotime((string) $row['fecha_inicio']);
                        $fin = strtotime((string) $row['fecha_fin']);
                        if ($ini && $fin && $fin >= $ini) {
                            return max(1, (int) round(($fin - $ini) / 60));
                        }
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}

if (! function_exists('ia_upsert_analisis')) {
    /**
     * @param  array<string, mixed>  $datos
     */
    function ia_upsert_analisis(PDO $pdo, array $datos): void
    {
        $sql = 'INSERT INTO ia_tickets_analisis (
                    ticket_id, tipo_origen, dependencia_id, categoria_ia, especialidad_requerida,
                    sintoma_clave, es_parche, motivo_parche_texto, parche_justificado,
                    ticket_reincidencia_id, tiempo_resolucion_min, created_at, updated_at
                ) VALUES (
                    :ticket_id, :tipo_origen, :dependencia_id, :categoria_ia, :especialidad_requerida,
                    :sintoma_clave, :es_parche, :motivo_parche_texto, :parche_justificado,
                    :ticket_reincidencia_id, :tiempo_resolucion_min, NOW(), NOW()
                )
                ON DUPLICATE KEY UPDATE
                    categoria_ia = COALESCE(VALUES(categoria_ia), categoria_ia),
                    especialidad_requerida = COALESCE(VALUES(especialidad_requerida), especialidad_requerida),
                    sintoma_clave = COALESCE(VALUES(sintoma_clave), sintoma_clave),
                    es_parche = IF(:es_cierre = 1, VALUES(es_parche), es_parche),
                    motivo_parche_texto = IF(:es_cierre2 = 1, VALUES(motivo_parche_texto), motivo_parche_texto),
                    ticket_reincidencia_id = IF(:es_cierre3 = 1, VALUES(ticket_reincidencia_id), ticket_reincidencia_id),
                    tiempo_resolucion_min = COALESCE(VALUES(tiempo_resolucion_min), tiempo_resolucion_min),
                    updated_at = NOW()';

        $esCierre = ! empty($datos['_es_cierre']) ? 1 : 0;
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':ticket_id' => (int) $datos['ticket_id'],
            ':tipo_origen' => (string) $datos['tipo_origen'],
            ':dependencia_id' => (int) $datos['dependencia_id'],
            ':categoria_ia' => $datos['categoria_ia'] !== '' ? mb_substr((string) $datos['categoria_ia'], 0, 120) : null,
            ':especialidad_requerida' => $datos['especialidad_requerida'] !== '' ? mb_substr((string) $datos['especialidad_requerida'], 0, 120) : null,
            ':sintoma_clave' => $datos['sintoma_clave'] !== '' ? mb_substr((string) $datos['sintoma_clave'], 0, 200) : null,
            ':es_parche' => ! empty($datos['es_parche']) ? 1 : 0,
            ':motivo_parche_texto' => $datos['motivo_parche_texto'] ?: null,
            ':parche_justificado' => ! empty($datos['parche_justificado']) ? 1 : 0,
            ':ticket_reincidencia_id' => ! empty($datos['ticket_reincidencia_id']) ? (int) $datos['ticket_reincidencia_id'] : null,
            ':tiempo_resolucion_min' => $datos['tiempo_resolucion_min'] !== null ? (int) $datos['tiempo_resolucion_min'] : null,
            ':es_cierre' => $esCierre,
            ':es_cierre2' => $esCierre,
            ':es_cierre3' => $esCierre,
        ]);
    }
}

if (! function_exists('ia_upsert_resultado_texto')) {
    function ia_upsert_resultado_texto(PDO $pdo, int $depId, string $tipo, int $refId, string $texto): void
    {
        $clean = trim($texto);
        if ($clean === '') {
            return;
        }
        $stmt = $pdo->prepare(
            'INSERT INTO ia_resultados_texto (dependencia_id, tipo, referencia_id, texto_resultado, updated_at)
             VALUES (:dep, :tipo, :ref, :txt, NOW())
             ON DUPLICATE KEY UPDATE texto_resultado = VALUES(texto_resultado), updated_at = NOW()'
        );
        $stmt->execute([
            ':dep' => $depId,
            ':tipo' => $tipo,
            ':ref' => $refId,
            ':txt' => $clean,
        ]);
    }
}

if (! function_exists('ia_procesar_lote')) {
    /**
     * Procesa un lote pequeño (10-15 eventos) de `ia_cola_eventos`.
     *
     * @return array{procesados: int, errores: int, omitidos: int, detalles: array<int, array<string, mixed>>}
     */
    function ia_procesar_lote(PDO $pdo, int $limit = 12, ?int $onlyDepId = null): array
    {
        ia_ensure_schema($pdo);
        $limit = max(1, min(25, $limit));

        $where = "c.estado = 'pendiente' AND c.intentos < 3";
        $params = [];
        if ($onlyDepId !== null && $onlyDepId > 0) {
            $where .= ' AND c.dependencia_id = :dep';
            $params[':dep'] = $onlyDepId;
        }

        $sql = "SELECT c.*
                FROM ia_cola_eventos c
                WHERE {$where}
                ORDER BY c.created_at ASC, c.id ASC
                LIMIT {$limit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $eventos = $stmt->fetchAll() ?: [];

        $client = new GeminiClient();
        $resumen = ['procesados' => 0, 'errores' => 0, 'omitidos' => 0, 'detalles' => []];

        foreach ($eventos as $ev) {
            $id = (int) $ev['id'];
            $depId = (int) $ev['dependencia_id'];
            $ticketId = (int) $ev['ticket_id'];
            $tipoEvento = (string) $ev['evento'];
            $intentos = (int) $ev['intentos'];
            $tipoOrigen = str_starts_with($tipoEvento, 'servicio_') ? 'servicio_programado' : 'ticket';

            $depCfg = ia_get_dependencia_config($pdo, $depId);
            if (! $depCfg['ia_activa']) {
                $pdo->prepare("UPDATE ia_cola_eventos SET estado = 'procesado', ultimo_error = 'IA desactivada en dependencia', processed_at = NOW() WHERE id = :id")
                    ->execute([':id' => $id]);
                $resumen['omitidos']++;
                continue;
            }

            $payload = json_decode((string) $ev['payload_json'], true);
            if (! is_array($payload)) {
                $payload = [];
            }

            $especialidades = ia_obtener_especialidades_dependencia($pdo, $depId);

            if ($tipoEvento === 'ticket_creado' || $tipoEvento === 'servicio_creado') {
                $resp = $client->clasificarIncidencia($payload, $especialidades);
                if (! $resp['ok']) {
                    $nuevoIntentos = $intentos + 1;
                    $nuevoEstado = (! empty($resp['retryable']) && $nuevoIntentos < 3) ? 'pendiente' : 'error';
                    $pdo->prepare(
                        'UPDATE ia_cola_eventos SET intentos = :int, estado = :est, ultimo_error = :err WHERE id = :id'
                    )->execute([
                        ':int' => $nuevoIntentos,
                        ':est' => $nuevoEstado,
                        ':err' => mb_substr((string) ($resp['error'] ?? 'Error desconocido'), 0, 1000),
                        ':id' => $id,
                    ]);
                    $resumen['errores']++;
                    $resumen['detalles'][] = ['id' => $id, 'evento' => $tipoEvento, 'ok' => false, 'error' => $resp['error'] ?? ''];
                    continue;
                }

                $d = $resp['data'] ?? [];
                ia_upsert_analisis($pdo, [
                    'ticket_id' => $ticketId,
                    'tipo_origen' => $tipoOrigen,
                    'dependencia_id' => $depId,
                    'categoria_ia' => (string) ($d['categoria_ia'] ?? ''),
                    'especialidad_requerida' => (string) ($d['especialidad_requerida'] ?? ''),
                    'sintoma_clave' => (string) ($d['sintoma_clave'] ?? ''),
                    'es_parche' => 0,
                    'motivo_parche_texto' => null,
                    'parche_justificado' => 0,
                    'ticket_reincidencia_id' => null,
                    'tiempo_resolucion_min' => null,
                    '_es_cierre' => false,
                ]);

                if (! empty($d['resumen_recomendacion'])) {
                    ia_upsert_resultado_texto($pdo, $depId, 'recomendacion_ticket', $ticketId, (string) $d['resumen_recomendacion']);
                }
            } else {
                // ticket_cerrado o servicio_cerrado
                $equipoId = isset($payload['equipo_id']) && is_numeric($payload['equipo_id']) ? (int) $payload['equipo_id'] : null;
                $areaId = isset($payload['area_id']) && is_numeric($payload['area_id']) ? (int) $payload['area_id'] : null;

                $cierresRecientes = ia_obtener_cierres_recientes(
                    $pdo,
                    $depId,
                    $tipoOrigen,
                    $ticketId,
                    $equipoId,
                    $areaId,
                    $depCfg['dias_ventana_reincidencia']
                );

                $resp = $client->auditarCierre($payload, $cierresRecientes, $depCfg['dias_ventana_reincidencia'], $especialidades);
                if (! $resp['ok']) {
                    $nuevoIntentos = $intentos + 1;
                    $nuevoEstado = (! empty($resp['retryable']) && $nuevoIntentos < 3) ? 'pendiente' : 'error';
                    $pdo->prepare(
                        'UPDATE ia_cola_eventos SET intentos = :int, estado = :est, ultimo_error = :err WHERE id = :id'
                    )->execute([
                        ':int' => $nuevoIntentos,
                        ':est' => $nuevoEstado,
                        ':err' => mb_substr((string) ($resp['error'] ?? 'Error desconocido'), 0, 1000),
                        ':id' => $id,
                    ]);
                    $resumen['errores']++;
                    $resumen['detalles'][] = ['id' => $id, 'evento' => $tipoEvento, 'ok' => false, 'error' => $resp['error'] ?? ''];
                    continue;
                }

                $d = $resp['data'] ?? [];
                $reincId = isset($d['ticket_reincidencia_id']) && (int) $d['ticket_reincidencia_id'] > 0
                    ? (int) $d['ticket_reincidencia_id']
                    : null;
                // Validar que el ID de reincidencia realmente exista en los cierres recientes enviados
                if ($reincId !== null) {
                    $validIds = array_map(static fn (array $r): int => (int) $r['id'], $cierresRecientes);
                    if (! in_array($reincId, $validIds, true)) {
                        $reincId = null;
                    }
                }

                $esParche = ! empty($d['es_parche']) ? 1 : 0;
                $motivoParche = trim((string) ($d['motivo_parche_texto'] ?? ''));
                $tipoParche = (string) ($d['tipo_parche'] ?? 'definitivo');
                if ($esParche === 1 && $motivoParche !== '' && $tipoParche !== 'definitivo') {
                    $etiqueta = $tipoParche === 'falta_material_autorizacion'
                        ? '[Falta de material/autorización] '
                        : '[Reparación provisional] ';
                    if (! str_starts_with($motivoParche, '[')) {
                        $motivoParche = $etiqueta . $motivoParche;
                    }
                }

                $tiempoMin = ia_calcular_tiempo_resolucion_min($pdo, $tipoOrigen, $ticketId, $payload);

                ia_upsert_analisis($pdo, [
                    'ticket_id' => $ticketId,
                    'tipo_origen' => $tipoOrigen,
                    'dependencia_id' => $depId,
                    'categoria_ia' => (string) ($d['categoria_ia'] ?? ''),
                    'especialidad_requerida' => (string) ($d['especialidad_requerida'] ?? ''),
                    'sintoma_clave' => (string) ($d['sintoma_clave'] ?? ''),
                    'es_parche' => $esParche,
                    'motivo_parche_texto' => $esParche ? $motivoParche : null,
                    'parche_justificado' => 0,
                    'ticket_reincidencia_id' => $reincId,
                    'tiempo_resolucion_min' => $tiempoMin,
                    '_es_cierre' => true,
                ]);

                if (! empty($d['resumen_auditoria'])) {
                    ia_upsert_resultado_texto($pdo, $depId, 'auditoria_cierre', $ticketId, (string) $d['resumen_auditoria']);
                }
            }

            $pdo->prepare(
                "UPDATE ia_cola_eventos SET estado = 'procesado', intentos = :int, ultimo_error = NULL, processed_at = NOW() WHERE id = :id"
            )->execute([
                ':int' => $intentos + 1,
                ':id' => $id,
            ]);

            $resumen['procesados']++;
            $resumen['detalles'][] = ['id' => $id, 'evento' => $tipoEvento, 'ok' => true];
        }

        return $resumen;
    }
}

// Ejecución directa vía CLI (cron) o vía HTTP protegida con IA_CRON_SECRET
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $limit = 12;
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--limit=')) {
            $limit = max(1, min(25, (int) substr($arg, 8)));
        }
    }
    try {
        $pdo = ia_get_pdo();
        $res = ia_procesar_lote($pdo, $limit);
        echo json_encode(['ok' => true, 'resultado' => $res], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Error procesar_cola: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
} elseif (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');
    $cfg = ia_get_config();
    $token = (string) ($_GET['token'] ?? $_SERVER['HTTP_X_IA_CRON_TOKEN'] ?? '');
    if ($cfg['cron_secret'] === '' || ! hash_equals($cfg['cron_secret'], $token)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'No autorizado.']);
        exit;
    }
    try {
        $limit = max(1, min(25, (int) ($_GET['limit'] ?? 12)));
        $pdo = ia_get_pdo();
        $res = ia_procesar_lote($pdo, $limit);
        echo json_encode(['ok' => true, 'resultado' => $res], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
}

