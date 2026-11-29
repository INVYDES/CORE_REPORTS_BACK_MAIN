<?php

namespace App\Support;

/**
 * Referencias externas de Mercado Pago soportadas por cReport:
 *  - Checkout Pro / legado: "CS-{licenciaId}-{dependenciaId}"
 *  - Checkout Bricks:       "dep_{dependenciaId}_plan_{planId}_{periodo}"
 */
final class PagoReferencia
{
    public static function bricks(int $dependenciaId, int $planId, string $periodo): string
    {
        $periodoNorm = $periodo === 'anual' ? 'anual' : 'mensual';

        return "dep_{$dependenciaId}_plan_{$planId}_{$periodoNorm}";
    }

    /**
     * @return array{licencia: int, dependencia: int, periodo?: string}|null
     */
    public static function parsear(?string $referencia): ?array
    {
        $referencia = trim((string) $referencia);

        if ($referencia === '') {
            return null;
        }

        // Formato Checkout Bricks: dep_{dependencia_id}_plan_{plan_id}_{periodo}
        if (preg_match('/^dep_(\d+)_plan_(\d+)_(mensual|anual)$/', $referencia, $m) === 1) {
            return [
                'dependencia' => (int) $m[1],
                'licencia' => (int) $m[2],
                'periodo' => $m[3],
            ];
        }

        // Formato Checkout Pro / legado: CS-{licenciaId}-{dependenciaId}
        if (str_starts_with($referencia, 'CS-')) {
            $partes = explode('-', $referencia);

            if (count($partes) === 3 && ctype_digit($partes[1]) && ctype_digit($partes[2])) {
                return [
                    'licencia' => (int) $partes[1],
                    'dependencia' => (int) $partes[2],
                ];
            }
        }

        return null;
    }

    /**
     * Indica si el pago fue generado para la dependencia indicada.
     */
    public static function perteneceA(?string $referencia, int $dependenciaId): bool
    {
        $datos = self::parsear($referencia);

        return $datos !== null && $datos['dependencia'] === $dependenciaId;
    }
}
