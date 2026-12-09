<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/procesar_cola.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

/**
 * Envía respuesta JSON y termina la ejecución limpiamente.
 *
 * @param  array<string, mixed>  $data
 */
function ia_json(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Autentica al usuario usando el Bearer token de Sanctum directamente contra
 * `personal_access_tokens` + `usuarios` (sin acoplar al kernel de Laravel).
 *
 * @return array{id: int, dependencia_id: int, rol: int, nombre: string, apellidos: string}|null
 */
function ia_authenticate_sanctum(PDO $pdo): ?array
{
    $authHeader = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';
    if ($authHeader === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower((string) $k) === 'authorization') {
                    $authHeader = (string) $v;
                    break;
                }
            }
        }
    }

    if (! preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
        return null;
    }

    $rawToken = trim($m[1]);
    if ($rawToken === '') {
        return null;
    }

    $tokenRow = null;
    if (str_contains($rawToken, '|')) {
        [$tokenIdStr, $plain] = explode('|', $rawToken, 2);
        $tokenId = (int) $tokenIdStr;
        if ($tokenId <= 0 || $plain === '') {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT tokenable_id, token, expires_at FROM personal_access_tokens WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $tokenId]);
        $row = $stmt->fetch();
        if (! is_array($row) || ! hash_equals((string) $row['token'], hash('sha256', $plain))) {
            return null;
        }
        $tokenRow = $row;
    } else {
        $stmt = $pdo->prepare(
            'SELECT tokenable_id, token, expires_at FROM personal_access_tokens WHERE token = :hash LIMIT 1'
        );
        $stmt->execute([':hash' => hash('sha256', $rawToken)]);
        $row = $stmt->fetch();
        if (! is_array($row)) {
            return null;
        }
        $tokenRow = $row;
    }

    if (! empty($tokenRow['expires_at']) && strtotime((string) $tokenRow['expires_at']) <= time()) {
        return null;
    }

    $uid = (int) $tokenRow['tokenable_id'];
    $uStmt = $pdo->prepare(
        'SELECT id, dependencia_id, rol, nombre, apellidos
         FROM usuarios
         WHERE id = :id AND deleted_at IS NULL AND estado = 1
         LIMIT 1'
    );
    $uStmt->execute([':id' => $uid]);
    $user = $uStmt->fetch();
    if (! is_array($user)) {
        return null;
    }

    return [
        'id' => (int) $user['id'],
        'dependencia_id' => (int) ($user['dependencia_id'] ?? 0),
        'rol' => (int) $user['rol'],
        'nombre' => (string) ($user['nombre'] ?? ''),
        'apellidos' => (string) ($user['apellidos'] ?? ''),
    ];
}

/**
 * Calcula puntaje 0-100 en SQL/PHP (sin gastar tokens de Gemini) y devuelve
 * exactamente las 3 mejores opciones de técnico ordenadas (1°, 2°, 3°).
 *
 * Ponderación:
 *  - Experiencia (40%): cierres en la misma categoría/especialidad + coincidencia de especialidad asignada
 *  - Velocidad (25%): tiempo promedio de resolución frente al promedio de la dependencia
 *  - Calidad / Cero parches (20%): % de cierres limpios (sin parches injustificados ni reincidencias)
 *  - Disponibilidad en tiempo real (15% + alerta de saturación): activos actuales vs max_tickets_saturado
 *
 * @param  array<string, mixed>  $depCfg
 * @return array<string, mixed>
 */
function ia_recomendar_tecnico(PDO $pdo, int $depId, array $depCfg, string $tipoOrigen, int $refId, string $categoriaHint = ''): array
{
    // 1. Resolver categoría/especialidad requerida desde ia_tickets_analisis o tabla origen
    $categoriaObj = trim($categoriaHint);
    $especialidadObj = trim($categoriaHint);
    $sintomaClave = '';
    $textoResumen = '';

    if ($refId > 0) {
        $stmtAn = $pdo->prepare(
            'SELECT categoria_ia, especialidad_requerida, sintoma_clave
             FROM ia_tickets_analisis
             WHERE dependencia_id = :dep AND tipo_origen = :tipo AND ticket_id = :ref
             LIMIT 1'
        );
        $stmtAn->execute([':dep' => $depId, ':tipo' => $tipoOrigen, ':ref' => $refId]);
        $an = $stmtAn->fetch();
        if (is_array($an)) {
            $categoriaObj = trim((string) ($an['categoria_ia'] ?: $categoriaObj));
            $especialidadObj = trim((string) ($an['especialidad_requerida'] ?: $categoriaObj));
            $sintomaClave = trim((string) ($an['sintoma_clave'] ?? ''));
        }

        $stmtTxt = $pdo->prepare(
            "SELECT texto_resultado FROM ia_resultados_texto
             WHERE dependencia_id = :dep AND tipo = 'recomendacion_ticket' AND referencia_id = :ref
             LIMIT 1"
        );
        $stmtTxt->execute([':dep' => $depId, ':ref' => $refId]);
        $textoResumen = (string) ($stmtTxt->fetchColumn() ?: '');

        // Respaldo: leer categoria_especialidad del ticket/servicio si aún no se procesa por IA
        if ($categoriaObj === '') {
            try {
                $tabla = $tipoOrigen === 'servicio_programado' ? 'servicios' : 'tickets';
                $stOrig = $pdo->prepare("SELECT categoria_especialidad FROM {$tabla} WHERE id = :id AND dependencia_id = :dep LIMIT 1");
                $stOrig->execute([':id' => $refId, ':dep' => $depId]);
                $origCat = trim((string) ($stOrig->fetchColumn() ?: ''));
                if ($origCat !== '') {
                    $categoriaObj = $origCat;
                    $especialidadObj = $origCat;
                }
            } catch (Throwable) {
                // ignorar
            }
        }
    }

    // 2. Técnicos y auxiliares activos de la dependencia (nunca administradores)
    $stmtTechs = $pdo->prepare(
        'SELECT id, nombre, apellidos, rol, categoria_especialidad
         FROM usuarios
         WHERE dependencia_id = :dep
           AND rol IN (3, 5)
           AND estado = 1
           AND deleted_at IS NULL
         ORDER BY nombre ASC'
    );
    $stmtTechs->execute([':dep' => $depId]);
    $tecnicos = $stmtTechs->fetchAll() ?: [];

    if ($tecnicos === []) {
        return [
            'ok' => true,
            'ia_activa' => true,
            'categoria_detectada' => $categoriaObj ?: null,
            'especialidad_requerida' => $especialidadObj ?: null,
            'sintoma_clave' => $sintomaClave ?: null,
            'resumen_ticket' => $textoResumen ?: null,
            'recomendaciones' => [],
        ];
    }

    // 3. Carga actual en tiempo real (tickets abiertos/en_proceso + servicios programados/en_proceso/vencido)
    $cargaPorTech = [];
    $stmtCargaT = $pdo->prepare(
        "SELECT usuario_asignado_id AS uid, COUNT(*) AS total
         FROM tickets
         WHERE dependencia_id = :dep
           AND usuario_asignado_id IS NOT NULL
           AND estatus IN ('abierto', 'en_proceso')
           AND deleted_at IS NULL
         GROUP BY usuario_asignado_id"
    );
    $stmtCargaT->execute([':dep' => $depId]);
    foreach ($stmtCargaT->fetchAll() as $r) {
        $uid = (int) $r['uid'];
        $cargaPorTech[$uid] = ($cargaPorTech[$uid] ?? 0) + (int) $r['total'];
    }

    $stmtCargaS = $pdo->prepare(
        "SELECT usuario_asignado_id AS uid, COUNT(*) AS total
         FROM servicios
         WHERE dependencia_id = :dep
           AND usuario_asignado_id IS NOT NULL
           AND estatus IN ('programado', 'en_proceso', 'vencido')
           AND deleted_at IS NULL
         GROUP BY usuario_asignado_id"
    );
    $stmtCargaS->execute([':dep' => $depId]);
    foreach ($stmtCargaS->fetchAll() as $r) {
        $uid = (int) $r['uid'];
        $cargaPorTech[$uid] = ($cargaPorTech[$uid] ?? 0) + (int) $r['total'];
    }

    // 4. Estadísticas históricas de cierres por técnico (combinando tickets cerrados + servicios realizados + ia_tickets_analisis)
    $sqlHist = "
        SELECT
            src.tecnico_id,
            COALESCE(ia.categoria_ia, src.cat_orig, 'General') AS cat_eff,
            COALESCE(ia.especialidad_requerida, src.cat_orig, '') AS esp_eff,
            COALESCE(ia.es_parche, 0) AS es_parche,
            COALESCE(ia.parche_justificado, 0) AS parche_justificado,
            ia.ticket_reincidencia_id,
            ia.tiempo_resolucion_min
        FROM (
            SELECT id AS ref_id, 'ticket' AS tipo_origen, usuario_asignado_id AS tecnico_id, categoria_especialidad AS cat_orig
            FROM tickets
            WHERE dependencia_id = :dep1 AND usuario_asignado_id IS NOT NULL AND estatus IN ('resuelto','cerrado') AND deleted_at IS NULL
            UNION ALL
            SELECT id AS ref_id, 'servicio_programado' AS tipo_origen, usuario_asignado_id AS tecnico_id, categoria_especialidad AS cat_orig
            FROM servicios
            WHERE dependencia_id = :dep2 AND usuario_asignado_id IS NOT NULL AND estatus = 'realizado' AND deleted_at IS NULL
        ) src
        LEFT JOIN ia_tickets_analisis ia
            ON ia.dependencia_id = :dep3
           AND ia.tipo_origen = src.tipo_origen
           AND ia.ticket_id = src.ref_id
    ";
    $stmtHist = $pdo->prepare($sqlHist);
    $stmtHist->execute([':dep1' => $depId, ':dep2' => $depId, ':dep3' => $depId]);
    $histRows = $stmtHist->fetchAll() ?: [];

    $targetNorm = mb_strtolower($especialidadObj !== '' ? $especialidadObj : $categoriaObj);
    $stats = [];
    $depTiemposCat = [];
    $depTiemposAll = [];

    foreach ($histRows as $h) {
        $uid = (int) $h['tecnico_id'];
        if (! isset($stats[$uid])) {
            $stats[$uid] = [
                'cierres_total' => 0,
                'cierres_cat' => 0,
                'tiempos_cat' => [],
                'tiempos_all' => [],
                'cierres_limpios' => 0,
                'parches_injustificados' => 0,
                'reincidencias' => 0,
            ];
        }

        $stats[$uid]['cierres_total']++;
        $catRow = mb_strtolower(trim((string) $h['cat_eff']));
        $espRow = mb_strtolower(trim((string) $h['esp_eff']));
        $matchCat = $targetNorm !== '' && (
            $catRow === $targetNorm ||
            $espRow === $targetNorm ||
            str_contains($catRow, $targetNorm) ||
            str_contains($espRow, $targetNorm)
        );
        if ($matchCat) {
            $stats[$uid]['cierres_cat']++;
        }

        $min = $h['tiempo_resolucion_min'] !== null ? (int) $h['tiempo_resolucion_min'] : null;
        if ($min !== null && $min > 0) {
            $stats[$uid]['tiempos_all'][] = $min;
            $depTiemposAll[] = $min;
            if ($matchCat) {
                $stats[$uid]['tiempos_cat'][] = $min;
                $depTiemposCat[] = $min;
            }
        }

        $parcheMalo = ((int) $h['es_parche'] === 1 && (int) $h['parche_justificado'] === 0);
        $esReinc = ! empty($h['ticket_reincidencia_id']);
        if ($parcheMalo) {
            $stats[$uid]['parches_injustificados']++;
        }
        if ($esReinc) {
            $stats[$uid]['reincidencias']++;
        }
        if (! $parcheMalo && ! $esReinc) {
            $stats[$uid]['cierres_limpios']++;
        }
    }

    $maxExpCat = 1;
    $maxExpTotal = 1;
    foreach ($stats as $st) {
        if ($st['cierres_cat'] > $maxExpCat) {
            $maxExpCat = $st['cierres_cat'];
        }
        if ($st['cierres_total'] > $maxExpTotal) {
            $maxExpTotal = $st['cierres_total'];
        }
    }

    $depAvgMin = count($depTiemposCat) > 0
        ? array_sum($depTiemposCat) / count($depTiemposCat)
        : (count($depTiemposAll) > 0 ? array_sum($depTiemposAll) / count($depTiemposAll) : 0.0);

    $maxSaturado = max(1, (int) $depCfg['max_tickets_saturado']);
    $scored = [];

    foreach ($tecnicos as $t) {
        $uid = (int) $t['id'];
        $nombre = trim(($t['nombre'] ?? '') . ' ' . ($t['apellidos'] ?? ''));
        $userEsp = trim((string) ($t['categoria_especialidad'] ?? ''));
        $st = $stats[$uid] ?? [
            'cierres_total' => 0,
            'cierres_cat' => 0,
            'tiempos_cat' => [],
            'tiempos_all' => [],
            'cierres_limpios' => 0,
            'parches_injustificados' => 0,
            'reincidencias' => 0,
        ];

        // 1. Experiencia (40 pts)
        $especialidadCoincide = $targetNorm !== '' && $userEsp !== '' && (
            mb_strtolower($userEsp) === $targetNorm ||
            str_contains(mb_strtolower($userEsp), $targetNorm) ||
            str_contains($targetNorm, mb_strtolower($userEsp))
        );
        if ($targetNorm !== '') {
            $baseExp = $especialidadCoincide ? 22.0 : 4.0;
            $histExp = $st['cierres_cat'] > 0
                ? (18.0 * ($st['cierres_cat'] / $maxExpCat))
                : min(8.0, 8.0 * ($st['cierres_total'] / $maxExpTotal));
            $ptsExp = min(40.0, $baseExp + $histExp);
        } else {
            $ptsExp = $st['cierres_total'] > 0
                ? min(40.0, 15.0 + 25.0 * ($st['cierres_total'] / $maxExpTotal))
                : 20.0;
        }

        // 2. Velocidad (25 pts)
        $techTiempos = count($st['tiempos_cat']) > 0 ? $st['tiempos_cat'] : $st['tiempos_all'];
        if (count($techTiempos) > 0 && $depAvgMin > 0) {
            $techAvg = array_sum($techTiempos) / count($techTiempos);
            $ratio = $depAvgMin / max(1.0, $techAvg); // > 1 = más rápido que el promedio
            $ptsVel = min(25.0, max(5.0, 15.0 * $ratio));
        } else {
            $ptsVel = 15.0; // neutral sin historial previo
        }

        // 3. Calidad / Cero parches (20 pts)
        if ($st['cierres_total'] > 0) {
            $tasaLimpia = $st['cierres_limpios'] / $st['cierres_total'];
            $ptsCal = round(20.0 * $tasaLimpia, 1);
        } else {
            $ptsCal = 16.0; // beneficio inicial a técnico nuevo
        }

        // 4. Disponibilidad en tiempo real (15 pts + alerta de saturación)
        $activos = (int) ($cargaPorTech[$uid] ?? 0);
        if ($activos >= $maxSaturado) {
            $estadoCarga = 'Saturado';
            $ptsDisp = 0.0;
        } elseif ($activos <= 1) {
            $estadoCarga = 'Libre';
            $ptsDisp = 15.0;
        } else {
            $estadoCarga = 'Normal';
            $ptsDisp = max(3.0, round(15.0 * (1.0 - ($activos / $maxSaturado)), 1));
        }

        $score = (int) round(min(100.0, max(0.0, $ptsExp + $ptsVel + $ptsCal + $ptsDisp)));

        // Explicación breve humana
        $razones = [];
        if ($especialidadCoincide) {
            $razones[] = "Especialidad {$userEsp}";
        } elseif ($userEsp !== '') {
            $razones[] = "Perfil {$userEsp}";
        }
        if ($st['cierres_cat'] > 0) {
            $razones[] = "{$st['cierres_cat']} cierres en categoría";
        } elseif ($st['cierres_total'] > 0) {
            $razones[] = "{$st['cierres_total']} cierres totales";
        }
        if ($st['cierres_total'] > 0) {
            $pctLimpio = (int) round(($st['cierres_limpios'] / $st['cierres_total']) * 100);
            $razones[] = "{$pctLimpio}% cierres limpios";
        }
        $razones[] = $estadoCarga === 'Saturado'
            ? "Saturado ({$activos} activos)"
            : "{$estadoCarga} ({$activos} activos)";

        $scored[] = [
            'tecnico_id' => $uid,
            'nombre' => $nombre,
            'rol' => (int) $t['rol'],
            'especialidad' => $userEsp ?: 'General',
            'score' => $score,
            'activos_actuales' => $activos,
            'max_tickets_saturado' => $maxSaturado,
            'estado_carga' => $estadoCarga,
            'desglose' => [
                'experiencia' => round($ptsExp, 1),
                'velocidad' => round($ptsVel, 1),
                'calidad' => round($ptsCal, 1),
                'disponibilidad' => round($ptsDisp, 1),
            ],
            'motivo' => implode(' · ', $razones),
        ];
    }

    usort($scored, static function (array $a, array $b): int {
        if ($a['score'] !== $b['score']) {
            return $b['score'] <=> $a['score'];
        }
        if ($a['activos_actuales'] !== $b['activos_actuales']) {
            return $a['activos_actuales'] <=> $b['activos_actuales'];
        }

        return strcmp($a['nombre'], $b['nombre']);
    });

    $top3 = array_slice($scored, 0, 3);
    foreach ($top3 as $idx => &$item) {
        $item['ranking'] = $idx + 1;
    }
    unset($item);

    return [
        'ok' => true,
        'ia_activa' => true,
        'categoria_detectada' => $categoriaObj ?: null,
        'especialidad_requerida' => $especialidadObj ?: null,
        'sintoma_clave' => $sintomaClave ?: null,
        'resumen_ticket' => $textoResumen ?: null,
        'recomendaciones' => $top3,
    ];
}

/**
 * Métricas IA para la sección de Métricas del Administrador:
 *  1. Fallas y equipos del mes (Top equipos, áreas, categorías IA / síntomas clave)
 *  2. Auditoría de cierres y saturación (carga en tiempo real, parches temporales, reincidencias, resumen_admin)
 *  3. KPIs de evaluación de técnicos (MTTR por especialidad, FTFR, Tasa de cierre definitivo, Volumen)
 *
 * @param  array<string, mixed>  $depCfg
 * @return array<string, mixed>
 */
function ia_metricas_admin(PDO $pdo, int $depId, array $depCfg, string $desde, string $hasta): array
{
    $desdeDt = $desde . ' 00:00:00';
    $hastaDt = $hasta . ' 23:59:59';
    $maxSaturado = max(1, (int) $depCfg['max_tickets_saturado']);

    // 1. Actividades del periodo (tickets + servicios programados) con su análisis IA
    $sqlAct = "
        SELECT
            src.ref_id,
            src.tipo_origen,
            src.folio,
            src.asunto,
            src.estatus,
            src.es_cerrado,
            src.fecha_ref,
            src.tecnico_id,
            src.area_nombre,
            src.equipo_nombre,
            COALESCE(ia.id, 0) AS analisis_id,
            COALESCE(ia.categoria_ia, src.cat_orig, 'Sin clasificar') AS categoria_ia,
            COALESCE(ia.especialidad_requerida, src.cat_orig, 'General') AS especialidad_requerida,
            COALESCE(ia.sintoma_clave, '') AS sintoma_clave,
            COALESCE(ia.es_parche, 0) AS es_parche,
            ia.motivo_parche_texto,
            COALESCE(ia.parche_justificado, 0) AS parche_justificado,
            ia.ticket_reincidencia_id,
            ia.tiempo_resolucion_min,
            TRIM(CONCAT(COALESCE(u.nombre,''), ' ', COALESCE(u.apellidos,''))) AS tecnico_nombre,
            u.deleted_at AS tecnico_archivado
        FROM (
            SELECT
                t.id AS ref_id, 'ticket' AS tipo_origen, t.folio, t.asunto, t.estatus,
                IF(t.estatus IN ('resuelto','cerrado'), 1, 0) AS es_cerrado,
                COALESCE(t.fecha_solicitud, t.created_at) AS fecha_ref,
                t.usuario_asignado_id AS tecnico_id,
                t.categoria_especialidad AS cat_orig,
                a.nombre AS area_nombre,
                e.nombre AS equipo_nombre
            FROM tickets t
            LEFT JOIN areas a ON a.id = t.area_id
            LEFT JOIN equipos e ON e.id = t.equipo_id
            WHERE t.dependencia_id = :dep1 AND t.deleted_at IS NULL
              AND COALESCE(t.fecha_solicitud, t.created_at) BETWEEN :d1 AND :h1
            UNION ALL
            SELECT
                s.id AS ref_id, 'servicio_programado' AS tipo_origen, s.folio, s.asunto, s.estatus,
                IF(s.estatus = 'realizado', 1, 0) AS es_cerrado,
                COALESCE(s.fecha_asignacion, s.created_at) AS fecha_ref,
                s.usuario_asignado_id AS tecnico_id,
                s.categoria_especialidad AS cat_orig,
                a.nombre AS area_nombre,
                e.nombre AS equipo_nombre
            FROM servicios s
            LEFT JOIN areas a ON a.id = s.area_id
            LEFT JOIN equipos e ON e.id = s.equipo_id
            WHERE s.dependencia_id = :dep2 AND s.deleted_at IS NULL
              AND COALESCE(s.fecha_asignacion, s.created_at) BETWEEN :d2 AND :h2
        ) src
        LEFT JOIN ia_tickets_analisis ia
            ON ia.dependencia_id = :dep3
           AND ia.tipo_origen = src.tipo_origen
           AND ia.ticket_id = src.ref_id
        LEFT JOIN usuarios u ON u.id = src.tecnico_id
        ORDER BY src.fecha_ref DESC
    ";
    $stmtAct = $pdo->prepare($sqlAct);
    $stmtAct->execute([
        ':dep1' => $depId, ':d1' => $desdeDt, ':h1' => $hastaDt,
        ':dep2' => $depId, ':d2' => $desdeDt, ':h2' => $hastaDt,
        ':dep3' => $depId,
    ]);
    $rows = $stmtAct->fetchAll() ?: [];

    // Mapa de cierres originales que tuvieron una reincidencia posterior (incluso en el mes siguiente)
    $reincOrigMap = [];
    $ventanaDias = max(1, (int) ($depCfg['dias_ventana_reincidencia'] ?? 25));
    $stReinc = $pdo->prepare(
        "SELECT tipo_origen, ticket_reincidencia_id
         FROM ia_tickets_analisis
         WHERE dependencia_id = :dep AND ticket_reincidencia_id IS NOT NULL"
    );
    $stReinc->execute([':dep' => $depId]);
    foreach ($stReinc->fetchAll() ?: [] as $rr) {
        $reincOrigMap[(string) $rr['tipo_origen'] . '-' . (int) $rr['ticket_reincidencia_id']] = true;
    }

    $topEquipos = [];
    $topAreas = [];
    $topCategorias = [];
    $topSintomas = [];
    $parches = [];
    $reincidencias = [];
    $kpiPorTech = [];

    foreach ($rows as $r) {
        $eq = trim((string) ($r['equipo_nombre'] ?? ''));
        if ($eq !== '') {
            $topEquipos[$eq] = ($topEquipos[$eq] ?? 0) + 1;
        }
        $ar = trim((string) ($r['area_nombre'] ?? ''));
        if ($ar !== '') {
            $topAreas[$ar] = ($topAreas[$ar] ?? 0) + 1;
        }
        $cat = trim((string) ($r['categoria_ia'] ?: 'Sin clasificar'));
        $topCategorias[$cat] = ($topCategorias[$cat] ?? 0) + 1;

        $sint = trim((string) ($r['sintoma_clave'] ?? ''));
        if ($sint !== '') {
            $topSintomas[$sint] = ($topSintomas[$sint] ?? 0) + 1;
        }

        if ((int) $r['es_parche'] === 1) {
            $parches[] = [
                'analisis_id' => (int) $r['analisis_id'],
                'ticket_id' => (int) $r['ref_id'],
                'tipo_origen' => (string) $r['tipo_origen'],
                'folio' => (string) $r['folio'],
                'asunto' => (string) $r['asunto'],
                'tecnico' => trim((string) ($r['tecnico_nombre'] ?: 'Sin asignar')),
                'categoria_ia' => $cat,
                'motivo_parche_texto' => (string) ($r['motivo_parche_texto'] ?? 'Reparación temporal detectada'),
                'parche_justificado' => ((int) $r['parche_justificado']) === 1,
                'fecha' => substr((string) $r['fecha_ref'], 0, 10),
            ];
        }

        if (! empty($r['ticket_reincidencia_id'])) {
            $reincidencias[] = [
                'ticket_id' => (int) $r['ref_id'],
                'tipo_origen' => (string) $r['tipo_origen'],
                'folio' => (string) $r['folio'],
                'asunto' => (string) $r['asunto'],
                'tecnico' => trim((string) ($r['tecnico_nombre'] ?: 'Sin asignar')),
                'categoria_ia' => $cat,
                'ticket_reincidencia_id' => (int) $r['ticket_reincidencia_id'],
                'fecha' => substr((string) $r['fecha_ref'], 0, 10),
            ];
        }

        // KPIs por técnico (sobre cierres del periodo)
        $uid = (int) ($r['tecnico_id'] ?? 0);
        if ((int) $r['es_cerrado'] === 1 && $uid > 0) {
            if (! isset($kpiPorTech[$uid])) {
                $kpiPorTech[$uid] = [
                    'tecnico_id' => $uid,
                    'nombre' => trim((string) ($r['tecnico_nombre'] ?: "Técnico #{$uid}")),
                    'archivado' => ! empty($r['tecnico_archivado']),
                    'cerrados' => 0,
                    'sin_reincidencia' => 0,
                    'definitivos' => 0,
                    'parches_justificados' => 0,
                    'parches_injustificados' => 0,
                    'tiempos_min' => [],
                    'por_especialidad' => [],
                ];
            }

            $kpiPorTech[$uid]['cerrados']++;
            $origKey = (string) $r['tipo_origen'] . '-' . (int) $r['ref_id'];
            $esReinc = ! empty($reincOrigMap[$origKey]);
            if (! $esReinc) {
                $kpiPorTech[$uid]['sin_reincidencia']++;
            }

            $esParche = ((int) $r['es_parche']) === 1;
            $justificado = ((int) $r['parche_justificado']) === 1;
            if (! $esParche) {
                $kpiPorTech[$uid]['definitivos']++;
            } elseif ($justificado) {
                $kpiPorTech[$uid]['parches_justificados']++;
            } else {
                $kpiPorTech[$uid]['parches_injustificados']++;
            }

            $min = $r['tiempo_resolucion_min'] !== null ? (int) $r['tiempo_resolucion_min'] : null;
            if ($min !== null && $min >= 0) {
                $kpiPorTech[$uid]['tiempos_min'][] = $min;
            }

            if (! isset($kpiPorTech[$uid]['por_especialidad'][$cat])) {
                $kpiPorTech[$uid]['por_especialidad'][$cat] = ['volumen' => 0, 'tiempos' => []];
            }
            $kpiPorTech[$uid]['por_especialidad'][$cat]['volumen']++;
            if ($min !== null && $min >= 0) {
                $kpiPorTech[$uid]['por_especialidad'][$cat]['tiempos'][] = $min;
            }
        }
    }

    $topFn = static function (array $map, int $limit = 6): array {
        arsort($map);
        $out = [];
        foreach (array_slice($map, 0, $limit, true) as $k => $v) {
            $out[] = ['nombre' => (string) $k, 'total' => (int) $v];
        }

        return $out;
    };

    // 2. Saturación en tiempo real por técnico activo
    $stmtTechs = $pdo->prepare(
        'SELECT id, nombre, apellidos, rol, categoria_especialidad
         FROM usuarios
         WHERE dependencia_id = :dep AND rol IN (3, 5) AND estado = 1 AND deleted_at IS NULL
         ORDER BY nombre ASC'
    );
    $stmtTechs->execute([':dep' => $depId]);
    $activosTechs = $stmtTechs->fetchAll() ?: [];

    $cargaT = [];
    $stCT = $pdo->prepare(
        "SELECT usuario_asignado_id AS uid, COUNT(*) AS c FROM tickets
         WHERE dependencia_id = :dep AND usuario_asignado_id IS NOT NULL AND estatus IN ('abierto','en_proceso') AND deleted_at IS NULL
         GROUP BY usuario_asignado_id"
    );
    $stCT->execute([':dep' => $depId]);
    foreach ($stCT->fetchAll() as $c) {
        $cargaT[(int) $c['uid']] = (int) $c['c'];
    }

    $cargaS = [];
    $stCS = $pdo->prepare(
        "SELECT usuario_asignado_id AS uid, COUNT(*) AS c FROM servicios
         WHERE dependencia_id = :dep AND usuario_asignado_id IS NOT NULL AND estatus IN ('programado','en_proceso','vencido') AND deleted_at IS NULL
         GROUP BY usuario_asignado_id"
    );
    $stCS->execute([':dep' => $depId]);
    foreach ($stCS->fetchAll() as $c) {
        $cargaS[(int) $c['uid']] = (int) $c['c'];
    }

    $saturacion = [];
    $saturadosCount = 0;
    foreach ($activosTechs as $t) {
        $uid = (int) $t['id'];
        $abiertos = ($cargaT[$uid] ?? 0) + ($cargaS[$uid] ?? 0);
        $estadoCarga = $abiertos >= $maxSaturado ? 'Saturado' : ($abiertos <= 1 ? 'Libre' : 'Normal');
        if ($estadoCarga === 'Saturado') {
            $saturadosCount++;
        }
        $saturacion[] = [
            'tecnico_id' => $uid,
            'nombre' => trim(($t['nombre'] ?? '') . ' ' . ($t['apellidos'] ?? '')),
            'especialidad' => (string) ($t['categoria_especialidad'] ?: 'General'),
            'tickets_abiertos' => $cargaT[$uid] ?? 0,
            'servicios_abiertos' => $cargaS[$uid] ?? 0,
            'activos_totales' => $abiertos,
            'max_tickets_saturado' => $maxSaturado,
            'estado_carga' => $estadoCarga,
        ];
    }
    usort($saturacion, static fn (array $a, array $b): int => $b['activos_totales'] <=> $a['activos_totales']);

    // 3. Formatear tabla de KPIs por técnico
    $kpisTecnicos = [];
    foreach ($kpiPorTech as $k) {
        $cerr = (int) $k['cerrados'];
        $ftfr = $cerr > 0 ? round(($k['sin_reincidencia'] / $cerr) * 100, 1) : null;
        // Tasa de cierre definitivo excluyendo parches justificados del denominador
        $denomDef = $cerr - $k['parches_justificados'];
        $tasaDefinitivo = $denomDef > 0 ? round(($k['definitivos'] / $denomDef) * 100, 1) : null;
        $mttrGlobal = count($k['tiempos_min']) > 0
            ? (int) round(array_sum($k['tiempos_min']) / count($k['tiempos_min']))
            : null;

        $mttrEspecialidades = [];
        foreach ($k['por_especialidad'] as $esp => $info) {
            $mttrEsp = count($info['tiempos']) > 0
                ? (int) round(array_sum($info['tiempos']) / count($info['tiempos']))
                : null;
            $mttrEspecialidades[] = [
                'especialidad' => (string) $esp,
                'volumen' => (int) $info['volumen'],
                'mttr_min' => $mttrEsp,
            ];
        }
        usort($mttrEspecialidades, static fn (array $a, array $b): int => $b['volumen'] <=> $a['volumen']);

        $kpisTecnicos[] = [
            'tecnico_id' => $k['tecnico_id'],
            'nombre' => $k['nombre'],
            'archivado' => $k['archivado'],
            'volumen_cerrado' => (int) $k['cerrados'],
            'mttr_min' => $mttrGlobal,
            'ftfr_pct' => $ftfr,
            'tasa_cierre_definitivo_pct' => $tasaDefinitivo,
            'parches_justificados' => (int) $k['parches_justificados'],
            'parches_injustificados' => (int) $k['parches_injustificados'],
            'especialidades' => $mttrEspecialidades,
        ];
    }
    usort($kpisTecnicos, static fn (array $a, array $b): int => $b['volumen_cerrado'] <=> $a['volumen_cerrado']);

    // 4. Cola pendiente
    $stCola = $pdo->prepare("SELECT COUNT(*) FROM ia_cola_eventos WHERE dependencia_id = :dep AND estado = 'pendiente'");
    $stCola->execute([':dep' => $depId]);
    $colaPendiente = (int) $stCola->fetchColumn();

    // 5. Resumen ejecutivo determinista + persistencia en ia_resultados_texto
    $topCatList = $topFn($topCategorias);
    $topEqList = $topFn($topEquipos);
    $topArList = $topFn($topAreas);
    $topSinList = $topFn($topSintomas);
    $parchesSinJustificar = count(array_filter($parches, static fn (array $p): bool => ! $p['parche_justificado']));

    $partesResumen = [];
    $partesResumen[] = sprintf('En el periodo %s a %s se registraron %d incidencias y servicios.', $desde, $hasta, count($rows));
    if (isset($topCatList[0])) {
        $partesResumen[] = sprintf('Categoría predominante: %s (%d casos).', $topCatList[0]['nombre'], $topCatList[0]['total']);
    }
    if (isset($topEqList[0])) {
        $partesResumen[] = sprintf('Equipo con mayor incidencia: %s (%d).', $topEqList[0]['nombre'], $topEqList[0]['total']);
    }
    if ($saturadosCount > 0) {
        $partesResumen[] = sprintf('Alerta de saturación: %d técnico(s) superan el límite de %d activos.', $saturadosCount, $maxSaturado);
    } else {
        $partesResumen[] = 'Sin técnicos saturados actualmente.';
    }
    if ($parchesSinJustificar > 0 || count($reincidencias) > 0) {
        $partesResumen[] = sprintf(
            'Auditoría de calidad: %d parche(s) temporal(es) sin justificar y %d reincidencia(s) en ventana de %d días.',
            $parchesSinJustificar,
            count($reincidencias),
            (int) $depCfg['dias_ventana_reincidencia']
        );
    } else {
        $partesResumen[] = 'Auditoría de calidad limpia: sin parches injustificados ni reincidencias detectadas.';
    }

    $resumenAdmin = implode(' ', $partesResumen);
    ia_upsert_resultado_texto($pdo, $depId, 'resumen_admin', 0, $resumenAdmin);

    return [
        'ok' => true,
        'ia_activa' => true,
        'periodo' => ['desde' => $desde, 'hasta' => $hasta],
        'config' => [
            'max_tickets_saturado' => $maxSaturado,
            'dias_ventana_reincidencia' => (int) $depCfg['dias_ventana_reincidencia'],
            'piloto_inicio' => $depCfg['piloto_inicio'],
            'piloto_fin' => $depCfg['piloto_fin'],
        ],
        'cola_pendiente' => $colaPendiente,
        'resumen_admin' => $resumenAdmin,
        'fallas_mes' => [
            'total_actividades' => count($rows),
            'top_equipos' => $topEqList,
            'top_areas' => $topArList,
            'top_categorias' => $topCatList,
            'top_sintomas' => $topSinList,
        ],
        'auditoria' => [
            'saturacion_tecnicos' => $saturacion,
            'parches' => $parches,
            'reincidencias' => $reincidencias,
        ],
        'kpis_tecnicos' => $kpisTecnicos,
    ];
}

// ============================================================================
// Router principal de /ia_module/api.php (solo cuando se ejecuta directamente)
// ============================================================================
if (! defined('IA_MODULE_AS_LIBRARY')) {
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    $pdo = ia_get_pdo();
    ia_ensure_schema($pdo);

    $user = ia_authenticate_sanctum($pdo);
    if ($user === null) {
        ia_json(['ok' => false, 'message' => 'No autenticado.'], 401);
    }

    $depId = $user['dependencia_id'];
    if ($user['rol'] === 4 && ! empty($_REQUEST['dependencia_id'])) {
        $depId = (int) $_REQUEST['dependencia_id'];
    }
    if ($depId <= 0) {
        ia_json(['ok' => true, 'ia_activa' => false, 'recomendaciones' => []]);
    }

    $depCfg = ia_get_dependencia_config($pdo, $depId);
    $action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'estado'));

    if ($action === 'estado') {
        ia_json([
            'ok' => true,
            'ia_activa' => $depCfg['ia_activa'],
            'max_tickets_saturado' => $depCfg['max_tickets_saturado'],
            'dias_ventana_reincidencia' => $depCfg['dias_ventana_reincidencia'],
            'piloto_inicio' => $depCfg['piloto_inicio'],
            'piloto_fin' => $depCfg['piloto_fin'],
        ]);
    }

    if (! $depCfg['ia_activa']) {
        ia_json([
            'ok' => true,
            'ia_activa' => false,
            'recomendaciones' => [],
        ]);
    }

    if ($action === 'recomendar_tecnico') {
        $tipo = (string) ($_REQUEST['tipo_origen'] ?? 'ticket');
        $tipoOrigen = $tipo === 'servicio_programado' ? 'servicio_programado' : 'ticket';
        $refId = (int) ($_REQUEST['referencia_id'] ?? $_REQUEST['ticket_id'] ?? 0);
        $catHint = trim((string) ($_REQUEST['categoria'] ?? ''));

        ia_json(ia_recomendar_tecnico($pdo, $depId, $depCfg, $tipoOrigen, $refId, $catHint));
    }

    if ($action === 'metricas_ia') {
        if (! in_array($user['rol'], [1, 2, 4], true)) {
            ia_json(['ok' => false, 'message' => 'Solo administradores pueden consultar métricas IA.'], 403);
        }

        $mes = trim((string) ($_GET['mes'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}$/', $mes) === 1) {
            $desde = $mes . '-01';
            $hasta = date('Y-m-t', strtotime($desde));
        } else {
            $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['desde'] ?? ''))
                ? (string) $_GET['desde']
                : date('Y-m-01');
            $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['hasta'] ?? ''))
                ? (string) $_GET['hasta']
                : date('Y-m-t');
        }

        ia_json(ia_metricas_admin($pdo, $depId, $depCfg, $desde, $hasta));
    }

    if ($action === 'justificar_parche') {
        if (! in_array($user['rol'], [1, 2, 4], true)) {
            ia_json(['ok' => false, 'message' => 'Sin permisos.'], 403);
        }

        $rawBody = file_get_contents('php://input');
        $body = json_decode($rawBody ?: '{}', true);
        if (! is_array($body)) {
            $body = $_POST;
        }

        $analisisId = (int) ($body['analisis_id'] ?? 0);
        $ticketId = (int) ($body['ticket_id'] ?? 0);
        $tipoOrigen = ($body['tipo_origen'] ?? 'ticket') === 'servicio_programado' ? 'servicio_programado' : 'ticket';
        $justificado = ! empty($body['parche_justificado']) ? 1 : 0;

        if ($analisisId > 0) {
            $stmt = $pdo->prepare(
                'UPDATE ia_tickets_analisis SET parche_justificado = :j, updated_at = NOW()
                 WHERE id = :id AND dependencia_id = :dep'
            );
            $stmt->execute([':j' => $justificado, ':id' => $analisisId, ':dep' => $depId]);
        } elseif ($ticketId > 0) {
            $stmt = $pdo->prepare(
                'UPDATE ia_tickets_analisis SET parche_justificado = :j, updated_at = NOW()
                 WHERE ticket_id = :tid AND tipo_origen = :tipo AND dependencia_id = :dep'
            );
            $stmt->execute([':j' => $justificado, ':tid' => $ticketId, ':tipo' => $tipoOrigen, ':dep' => $depId]);
        } else {
            ia_json(['ok' => false, 'message' => 'Falta analisis_id o ticket_id.'], 422);
        }

        ia_json([
            'ok' => true,
            'parche_justificado' => $justificado === 1,
            'message' => $justificado === 1
                ? 'Parche marcado como justificado por material/autorización.'
                : 'Justificación retirada.',
        ]);
    }

    if ($action === 'procesar_cola') {
        if (! in_array($user['rol'], [1, 2, 4], true)) {
            ia_json(['ok' => false, 'message' => 'Sin permisos.'], 403);
        }

        $res = ia_procesar_lote($pdo, 10, $depId);
        ia_json(['ok' => true, 'resultado' => $res]);
    }

    ia_json(['ok' => false, 'message' => 'Acción no reconocida.'], 400);
} catch (Throwable $e) {
    ia_json(['ok' => false, 'ia_activa' => false, 'message' => 'Módulo IA temporalmente no disponible.'], 200);
}
}

