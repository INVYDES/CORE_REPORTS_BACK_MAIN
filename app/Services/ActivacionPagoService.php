<?php

namespace App\Services;

use App\Models\Dependencia;
use App\Models\PagoLicencia;
use App\Support\PagoReferencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Registra un pago aprobado de cualquier pasarela y activa la licencia una
 * sola vez (idempotente: el mismo pago puede llegar por webhook y por la
 * pantalla de regreso al mismo tiempo).
 */
class ActivacionPagoService
{
    public function __construct(
        private LicenciaService $licencias,
        private CorreoAutomatizadoService $correos,
    ) {}

    /**
     * @param  string  $metodo  mercadopago | paypal | …
     * @param  string  $paymentId  identificador del cobro en la pasarela
     * @param  string  $referencia  referencia externa CS-{licencia}-{dependencia}
     * @param  string|null  $preferenciaId  orden o preferencia de la pasarela, si la hay
     * @return bool true si la licencia se activó en esta llamada
     */
    public function registrarAprobado(string $metodo, string $paymentId, string $referencia, float $monto, ?string $preferenciaId = null): bool
    {
        $datos = PagoReferencia::parsear($referencia);

        if ($datos === null) {
            Log::warning('Pago con referencia desconocida', ['metodo' => $metodo, 'ref' => $referencia]);

            return false;
        }

        $dependencia = Dependencia::find($datos['dependencia']);
        $licencia = $this->licencias->resolverLicencia($datos['licencia']);

        if (! $dependencia || ! $licencia) {
            Log::error('Pago con referencia inexistente', $datos + ['metodo' => $metodo]);

            return false;
        }

        $pago = PagoLicencia::firstOrNew(['payment_id' => $paymentId]);

        if ($pago->exists && $pago->procesado_en !== null) {
            return false;
        }

        if (! $pago->exists) {
            // Reutilizar el registro pendiente creado al iniciar el cobro.
            $pendiente = PagoLicencia::query()
                ->when($preferenciaId, fn ($q) => $q->where('preferencia_id', $preferenciaId),
                    fn ($q) => $q->where('external_reference', $referencia))
                ->whereNull('payment_id')
                ->latest()
                ->first();

            if ($pendiente) {
                $pago = $pendiente;
                $pago->payment_id = $paymentId;
            }
        }

        $pago->fill([
            'dependencia_id' => $dependencia->id,
            'licencia_id' => $licencia->exists ? $licencia->id : $pago->licencia_id,
            'preferencia_id' => $preferenciaId ?? $pago->preferencia_id,
            'external_reference' => $referencia,
            'estado' => 'aprobado',
            'metodo' => $metodo,
            'monto' => $monto,
            'moneda' => 'MXN',
            'pagado_en' => now(),
        ])->save();

        $procesadoAhora = false;

        DB::transaction(function () use ($pago, $dependencia, $licencia, $metodo, $monto, $paymentId, &$procesadoAhora) {
            $bloqueado = PagoLicencia::whereKey($pago->id)->lockForUpdate()->first();

            if (! $bloqueado || $bloqueado->procesado_en !== null) {
                return;
            }

            $this->licencias->activarLicencia($dependencia, $licencia, $metodo, $monto, $paymentId);

            $bloqueado->procesado_en = now();
            $bloqueado->save();
            $procesadoAhora = true;
        });

        if ($procesadoAhora) {
            $this->correos->enviarPagoConfirmado($dependencia->fresh() ?? $dependencia, $licencia, $monto, $paymentId);
        }

        return $procesadoAhora;
    }
}
