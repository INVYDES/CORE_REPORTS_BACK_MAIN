<?php

namespace App\Services;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Models\PagoLicencia;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pago con tarjeta de crédito o débito capturada en CsRecords.
 *
 * La tarjeta se escribe en el formulario seguro de Mercado Pago (Card Payment
 * Brick): los números nunca llegan a este servidor, solo un token de un uso.
 * Aquí se cobra ese token con la cuenta de Mercado Pago configurada.
 *
 * El "intento" es el registro pendiente en pagos_licencia (metodo = tarjeta,
 * preferencia_id = código aleatorio). Fija plan y monto: el navegador nunca
 * decide cuánto se cobra.
 */
class PagoTarjetaService
{
    public const METODO = 'tarjeta';

    private const API = 'https://api.mercadopago.com';

    /** Mensajes en español para los rechazos más comunes de Mercado Pago. */
    private const RECHAZOS = [
        'cc_rejected_insufficient_amount' => 'La tarjeta no tiene fondos suficientes.',
        'cc_rejected_bad_filled_security_code' => 'El código de seguridad (CVV) es incorrecto.',
        'cc_rejected_bad_filled_date' => 'La fecha de vencimiento es incorrecta.',
        'cc_rejected_bad_filled_card_number' => 'El número de tarjeta es incorrecto.',
        'cc_rejected_bad_filled_other' => 'Revisa los datos de la tarjeta.',
        'cc_rejected_call_for_authorize' => 'Tu banco pide que autorices el pago. Llámalo y vuelve a intentar.',
        'cc_rejected_card_disabled' => 'La tarjeta está desactivada. Actívala con tu banco o usa otra.',
        'cc_rejected_duplicated_payment' => 'Ya se hizo un pago igual. Revisa tu correo antes de intentar de nuevo.',
        'cc_rejected_high_risk' => 'El pago fue rechazado por seguridad. Intenta con otra tarjeta.',
        'cc_rejected_max_attempts' => 'Llegaste al límite de intentos. Usa otra tarjeta.',
        'cc_rejected_blacklist' => 'No pudimos procesar el pago con esta tarjeta. Usa otra.',
    ];

    public function __construct(
        private MercadoPagoCuentaService $cuenta,
        private ActivacionPagoService $activacion,
    ) {}

    public function disponible(): bool
    {
        return $this->cuenta->habilitado() && $this->cuenta->publicKey() !== '';
    }

    /** Crea el intento de pago y devuelve su código. */
    public function crearIntento(Dependencia $dependencia, Licencia $licencia, float $precio): string
    {
        $codigo = 'tj_'.Str::random(40);

        PagoLicencia::create([
            'dependencia_id' => $dependencia->id,
            'licencia_id' => $licencia->exists ? $licencia->id : null,
            'preferencia_id' => $codigo,
            'external_reference' => 'CS-'.$licencia->id.'-'.$dependencia->id,
            'estado' => 'pendiente',
            'metodo' => self::METODO,
            'monto' => $precio,
            'moneda' => 'MXN',
        ]);

        return $codigo;
    }

    public function buscarIntento(string $codigo): ?PagoLicencia
    {
        if (! str_starts_with($codigo, 'tj_')) {
            return null;
        }

        return PagoLicencia::where('preferencia_id', $codigo)->where('metodo', self::METODO)->first();
    }

    /**
     * Cobra con el token del formulario de tarjeta.
     *
     * @param  array{token: string, payment_method_id: string, issuer_id?: string|int|null, installments?: int, payer?: array<string, mixed>}  $tarjeta
     * @return array{estado: string, mensaje: string}
     */
    public function cobrar(PagoLicencia $intento, array $tarjeta): array
    {
        if ($intento->procesado_en !== null) {
            return ['estado' => 'aprobado', 'mensaje' => 'Este pago ya fue aprobado.'];
        }

        $this->cuenta->aplicar(); // falla con mensaje claro si no hay token

        $dependencia = $intento->dependencia_id ? Dependencia::find($intento->dependencia_id) : null;
        $email = (string) (data_get($tarjeta, 'payer.email') ?: $dependencia?->correo_contacto);
        $identificacion = data_get($tarjeta, 'payer.identification');

        $cuerpo = array_filter([
            'transaction_amount' => (float) $intento->monto,
            'token' => $tarjeta['token'],
            'description' => 'Licencia CsRecords',
            'installments' => 1,
            'payment_method_id' => $tarjeta['payment_method_id'],
            'issuer_id' => ! empty($tarjeta['issuer_id']) ? (int) $tarjeta['issuer_id'] : null,
            'payer' => array_filter([
                'email' => $email,
                'identification' => is_array($identificacion) && ! empty($identificacion['number']) ? $identificacion : null,
            ]),
            'external_reference' => $intento->external_reference,
            'statement_descriptor' => 'CsRecords',
            // Aprobado o rechazado al momento.
            'binary_mode' => true,
            'notification_url' => rtrim((string) config('app.url'), '/').'/api/v1/mercadopago/licencia-webhook',
            'metadata' => ['intento' => $intento->preferencia_id],
        ], fn ($v) => $v !== null && $v !== []);

        $respuesta = Http::withToken($this->cuenta->token())
            ->acceptJson()
            ->timeout(30)
            // Por tarjeta (token de un uso): reintentar con la misma no cobra dos veces,
            // y probar con otra tarjeta sí crea un pago nuevo.
            ->withHeaders(['X-Idempotency-Key' => $intento->preferencia_id.'-'.substr(hash('sha256', $tarjeta['token']), 0, 24)])
            ->post(self::API.'/v1/payments', $cuerpo);

        if (! $respuesta->successful()) {
            Log::warning('Mercado Pago rechazó la creación del pago con tarjeta', [
                'intento' => $intento->id,
                'http' => $respuesta->status(),
                'error' => $respuesta->json('message'),
            ]);

            return [
                'estado' => 'rechazado',
                'mensaje' => 'No pudimos procesar la tarjeta. Revisa los datos o usa otra tarjeta.',
            ];
        }

        $pago = (array) $respuesta->json();
        $estado = (string) ($pago['status'] ?? '');
        $detalle = (string) ($pago['status_detail'] ?? '');

        if ($estado === 'approved') {
            $monto = (float) ($pago['transaction_amount'] ?? 0);

            if (abs($monto - (float) $intento->monto) > 0.009) {
                Log::error('Pago con tarjeta por monto distinto', ['intento' => $intento->id, 'monto' => $monto]);

                return ['estado' => 'rechazado', 'mensaje' => 'El pago no coincide con el plan. Contacta a soporte.'];
            }

            $this->activacion->registrarAprobado(
                self::METODO,
                (string) $pago['id'],
                (string) $intento->external_reference,
                $monto,
                $intento->preferencia_id,
            );

            return ['estado' => 'aprobado', 'mensaje' => '¡Pago aprobado! Tu licencia está activa.'];
        }

        if (in_array($estado, ['in_process', 'pending', 'authorized'], true)) {
            return [
                'estado' => 'pendiente',
                'mensaje' => 'Tu banco está revisando el pago. Te avisaremos por correo cuando se apruebe.',
            ];
        }

        return [
            'estado' => 'rechazado',
            'mensaje' => self::RECHAZOS[$detalle] ?? 'El pago fue rechazado. Intenta con otra tarjeta.',
        ];
    }
}
