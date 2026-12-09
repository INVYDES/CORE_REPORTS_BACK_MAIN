<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Expone el módulo de IA bajo /api/v1/ia usando la conexión PDO y sesión
 * Sanctum existentes en Laravel, evitando depender de copias externas en el webroot.
 */
class IaController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['ok' => false, 'message' => 'No autenticado.'], 401);
        }

        $apiFile = base_path('ia_module/api.php');
        if (! is_file($apiFile)) {
            return response()->json(['ok' => false, 'ia_activa' => false, 'recomendaciones' => []]);
        }

        try {
            if (! defined('IA_MODULE_AS_LIBRARY')) {
                define('IA_MODULE_AS_LIBRARY', true);
            }
            require_once $apiFile;

            $pdo = DB::connection()->getPdo();
            ia_ensure_schema($pdo);

            $depId = (int) ($user->dependencia_id ?? 0);
            if ((int) $user->rol === 4 && $request->filled('dependencia_id')) {
                $depId = (int) $request->input('dependencia_id');
            }
            if ($depId <= 0) {
                return response()->json(['ok' => true, 'ia_activa' => false, 'recomendaciones' => []]);
            }

            $depCfg = ia_get_dependencia_config($pdo, $depId);
            $action = trim((string) $request->input('action', 'estado'));

            if ($action === 'estado') {
                return response()->json([
                    'ok' => true,
                    'ia_activa' => $depCfg['ia_activa'],
                    'max_tickets_saturado' => $depCfg['max_tickets_saturado'],
                    'dias_ventana_reincidencia' => $depCfg['dias_ventana_reincidencia'],
                    'piloto_inicio' => $depCfg['piloto_inicio'],
                    'piloto_fin' => $depCfg['piloto_fin'],
                ]);
            }

            if (! $depCfg['ia_activa']) {
                return response()->json([
                    'ok' => true,
                    'ia_activa' => false,
                    'recomendaciones' => [],
                ]);
            }

            if ($action === 'recomendar_tecnico') {
                $tipo = (string) $request->input('tipo_origen', 'ticket');
                $tipoOrigen = $tipo === 'servicio_programado' ? 'servicio_programado' : 'ticket';
                $refId = (int) ($request->input('referencia_id') ?? $request->input('ticket_id') ?? 0);
                $catHint = trim((string) $request->input('categoria', ''));

                return response()->json(ia_recomendar_tecnico($pdo, $depId, $depCfg, $tipoOrigen, $refId, $catHint));
            }

            if ($action === 'metricas_ia') {
                if (! in_array((int) $user->rol, [1, 2, 4], true)) {
                    return response()->json(['ok' => false, 'message' => 'Solo administradores pueden consultar métricas IA.'], 403);
                }

                $mes = trim((string) $request->input('mes', ''));
                if (preg_match('/^\d{4}-\d{2}$/', $mes) === 1) {
                    $desde = $mes.'-01';
                    $hasta = date('Y-m-t', strtotime($desde));
                } else {
                    $rawDesde = (string) $request->input('desde', '');
                    $rawHasta = (string) $request->input('hasta', '');
                    $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDesde) ? $rawDesde : date('Y-m-01');
                    $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawHasta) ? $rawHasta : date('Y-m-t');
                }

                return response()->json(ia_metricas_admin($pdo, $depId, $depCfg, $desde, $hasta));
            }

            if ($action === 'justificar_parche') {
                if (! in_array((int) $user->rol, [1, 2, 4], true)) {
                    return response()->json(['ok' => false, 'message' => 'Sin permisos.'], 403);
                }

                $analisisId = (int) $request->input('analisis_id', 0);
                $ticketId = (int) $request->input('ticket_id', 0);
                $tipoOrigen = $request->input('tipo_origen') === 'servicio_programado' ? 'servicio_programado' : 'ticket';
                $justificado = $request->boolean('parche_justificado') ? 1 : 0;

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
                    return response()->json(['ok' => false, 'message' => 'Falta analisis_id o ticket_id.'], 422);
                }

                return response()->json([
                    'ok' => true,
                    'parche_justificado' => $justificado === 1,
                    'message' => $justificado === 1
                        ? 'Parche marcado como justificado por material/autorización.'
                        : 'Justificación retirada.',
                ]);
            }

            if ($action === 'procesar_cola') {
                if (! in_array((int) $user->rol, [1, 2, 4], true)) {
                    return response()->json(['ok' => false, 'message' => 'Sin permisos.'], 403);
                }

                $res = ia_procesar_lote($pdo, 10, $depId);

                return response()->json(['ok' => true, 'resultado' => $res]);
            }

            return response()->json(['ok' => false, 'message' => 'Acción no reconocida.'], 400);
        } catch (\Throwable) {
            return response()->json([
                'ok' => false,
                'ia_activa' => false,
                'message' => 'Módulo IA temporalmente no disponible.',
            ], 200);
        }
    }
}

