<?php

declare(strict_types=1);

/**
 * Puente seguro (fail-safe) entre el core de cReport y `ia_cola_eventos`.
 * Regla crítica:
 *  - Si `ia_activa = 0`, si las tablas no existen o si ocurre cualquier error,
 *    no lanza excepciones ni afecta el flujo normal de Tickets/Servicios.
 */
final class IaEventQueueBridge
{
    /**
     * Encola un evento ligero solo si la dependencia tiene `ia_activa = 1`.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function enqueue(
        int $dependenciaId,
        string $evento,
        int $ticketId,
        array $payload
    ): void {
        if ($dependenciaId <= 0 || $ticketId <= 0) {
            return;
        }

        $eventosValidos = ['ticket_creado', 'ticket_cerrado', 'servicio_creado', 'servicio_cerrado'];
        if (! in_array($evento, $eventosValidos, true)) {
            return;
        }

        try {
            // Reutilizar la conexión PDO ya abierta de Laravel si está disponible (cero overhead)
            $pdo = null;
            if (class_exists(\Illuminate\Support\Facades\DB::class)) {
                $pdo = \Illuminate\Support\Facades\DB::connection()->getPdo();
            } else {
                require_once __DIR__ . '/db.php';
                $pdo = ia_get_pdo();
            }

            if (! $pdo instanceof \PDO) {
                return;
            }

            // Verificar bandera ia_activa para esta dependencia_id
            $stmtCfg = $pdo->prepare(
                'SELECT ia_activa FROM ia_config_dependencia WHERE dependencia_id = :dep LIMIT 1'
            );
            $stmtCfg->execute([':dep' => $dependenciaId]);
            $row = $stmtCfg->fetch(\PDO::FETCH_ASSOC);
            if (! is_array($row) || ((int) ($row['ia_activa'] ?? 0)) !== 1) {
                return;
            }

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return;
            }

            $stmtIns = $pdo->prepare(
                "INSERT INTO ia_cola_eventos (dependencia_id, evento, ticket_id, payload_json, estado, intentos, created_at)
                 VALUES (:dep, :ev, :tid, :payload, 'pendiente', 0, NOW())"
            );
            $stmtIns->execute([
                ':dep' => $dependenciaId,
                ':ev' => $evento,
                ':tid' => $ticketId,
                ':payload' => $json,
            ]);
        } catch (\Throwable) {
            // Aislamiento total: jamás interrumpir el flujo principal de cReport
        }
    }
}

