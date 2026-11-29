<?php

namespace App\Services;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Models\PagoLicencia;
use App\Support\PagoReferencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use MercadoPago\Client\Common\RequestOptions;
use MercadoPago\Client\Payment\PaymentClient;
use MercadoPago\Client\Preference\PreferenceClient;
use MercadoPago\Exceptions\MPApiException;
use MercadoPago\MercadoPagoConfig;

/**
 * Procesamiento de pagos embebidos con Mercado Pago Checkout Bricks
 * (Payment Brick + Status Screen Brick) usando el SDK oficial PHP v3.
 *
 * - Coexiste con Checkout Pro controlado por config('services.mercadopago.use_checkout_bricks').
 * - El monto siempre se consulta en BD (nunca se confía en el monto enviado desde el navegador).
 * - Todas las creaciones de pago envían X-Idempotency-Key único por intento.
 * - Soporta tarjetas (aprobación/rechazo inmediato), efectivo/OXXO (pendiente → webhook) y Wallet MP.
 */
class MercadoPagoBricksService
{
    public const METODO = 'mercadopago_bricks';

    /** Mensajes legibles en español para status_detail frecuentes en México (MLM). */
    private const MENSAJES_DETALLE = [
        'accredited' => '¡Pago acreditado! Tu licencia se activó correctamente.',
        'pending_waiting_payment' => 'Referencia generada. Tu licencia se activará automáticamente cuando se confirme el pago.',
        'pending_waiting_transfer' => 'Esperando la transferencia. Tu licencia se activará al confirmarse el pago.',
        'pending_contingency' => 'Mercado Pago está procesando tu pago. Te avisaremos por correo cuando se apruebe.',
        'pending_review_manual' => 'Tu pago está en revisión de seguridad. Te notificaremos en cuanto se confirme.',
        'cc_rejected_insufficient_amount' => 'La tarjeta no tiene fondos suficientes.',
        'cc_rejected_bad_filled_security_code' => 'El código de seguridad (CVV) es incorrecto.',
        'cc_rejected_bad_filled_date' => 'La fecha de vencimiento es incorrecta.',
        'cc_rejected_bad_filled_card_number' => 'El número de tarjeta es incorrecto.',
        'cc_rejected_bad_filled_other' => 'Revisa los datos ingresados de tu tarjeta.',
        'cc_rejected_call_for_authorize' => 'Debes autorizar el pago con tu banco e intentar de nuevo.',
        'cc_rejected_card_disabled' => 'La tarjeta no está activa para compras en línea.',
        'cc_rejected_duplicated_payment' => 'Ya existe un pago idéntico reciente. Verifica antes de reintentar.',
        'cc_rejected_high_risk' => 'El pago fue rechazado por seguridad. Intenta con otro medio de pago.',
        'cc_rejected_max_attempts' => 'Superaste el límite de intentos permitidos. Usa otra tarjeta o efectivo.',
        'cc_rejected_other_reason' => 'Tu banco rechazó el pago. Intenta con otra tarjeta o pago en efectivo.',
    ];

    public function __construct(
        private LicenciaService $licencias,
        private CorreoAutomatizadoService $correos,
    ) {}

    /**
     * Estado de coexistencia expuesto al frontend autenticado.
     *
     * @return array{use_checkout_bricks: bool, bricks_disponible: bool, public_key: string, modo: string}
     */
    public function configPublica(): array
    {
        $useBricks = (bool) config('services.mercadopago.use_checkout_bricks', false);
        $token = trim((string) config('services.mercadopago.token', ''));
        $publicKey = trim((string) config('services.mercadopago.public_key', ''));
        $modo = (string) config('services.mercadopago.modo', 'produccion');

        return [
            'use_checkout_bricks' => $useBricks,
            'bricks_disponible' => $useBricks && $token !== '' && $publicKey !== '',
            'public_key' => $useBricks ? $publicKey : '',
            'modo' => $modo,
        ];
    }

    /**
     * Precio autoritativo calculado desde la BD para un plan y periodo.
     */
    public function calcularPrecio(Licencia $licencia, string $periodo): float
    {
        if ($periodo === 'anual' && $licencia->precio_anual !== null && (float) $licencia->precio_anual > 0) {
            return round((float) $licencia->precio_anual, 2);
        }

        return round((float) $licencia->precio, 2);
    }

    /**
     * Prepara los datos de inicialización para Payment Brick (incluyendo preferenceId opcional
     * para habilitar pago con cuenta de Mercado Pago).
     *
     * @return array<string, mixed>
     */
    public function inicializar(
        Dependencia $dependencia,
        Licencia $licencia,
        string $periodo,
        string $nombre,
        string $email,
    ): array {
        $token = trim((string) config('services.mercadopago.token', ''));
        $publicKey = trim((string) config('services.mercadopago.public_key', ''));

        if ($token === '' || $publicKey === '') {
            throw new \RuntimeException('Mercado Pago Bricks requiere Access Token y Public Key configurados.');
        }

        $monto = $this->calcularPrecio($licencia, $periodo);
        if ($monto <= 0) {
            throw new \DomainException('El plan seleccionado no requiere cobro en pasarela.');
        }

        $referencia = PagoReferencia::bricks($dependencia->id, (int) $licencia->id, $periodo);
        $idempotencyKey = (string) Str::uuid();
        $preferenceId = $this->crearPreferenciaOpcionalParaWallet(
            $token,
            $dependencia,
            $licencia,
            $periodo,
            $monto,
            $referencia,
            $nombre,
            $email,
            $idempotencyKey,
        );

        return [
            'public_key' => $publicKey,
            'amount' => $monto,
            'currency' => 'MXN',
            'preference_id' => $preferenceId,
            'plan_id' => (int) $licencia->id,
            'plan_nombre' => (string) $licencia->nombre,
            'periodo' => $periodo,
            'dependencia_id' => (int) $dependencia->id,
            'external_reference' => $referencia,
            'idempotency_key' => $idempotencyKey,
            'payer_email' => $email,
            'modo' => (string) config('services.mercadopago.modo', 'produccion'),
        ];
    }

    /**
     * Procesa el payload enviado por Payment Brick mediante PaymentClient (SDK oficial PHP).
     * El monto se resuelve siempre desde la base de datos (ignora transaction_amount del cliente).
     *
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    public function procesarPago(
        Dependencia $dependencia,
        Licencia $licencia,
        string $periodo,
        string $emailFallback,
        array $formData,
        ?string $idempotencyKey = null,
    ): array {
        $token = trim((string) config('services.mercadopago.token', ''));
        if ($token === '') {
            throw new \RuntimeException('Mercado Pago no está configurado (Access Token vacío).');
        }

        $montoReal = $this->calcularPrecio($licencia, $periodo);
        if ($montoReal <= 0) {
            throw new \DomainException('El plan seleccionado es gratuito y no requiere cobro.');
        }

        $paymentMethodId = trim((string) ($formData['payment_method_id'] ?? ''));
        if ($paymentMethodId === '') {
            throw new \InvalidArgumentException('Falta el método de pago (payment_method_id).');
        }

        $referencia = PagoReferencia::bricks($dependencia->id, (int) $licencia->id, $periodo);
        $claveIdempotencia = $this->normalizarIdempotencyKey($idempotencyKey);

        $payerEmail = trim((string) (data_get($formData, 'payer.email') ?: $emailFallback ?: $dependencia->correo_contacto));
        $payer = array_filter([
            'email' => $payerEmail !== '' ? $payerEmail : null,
            'first_name' => $this->limpiarTexto(data_get($formData, 'payer.first_name')),
            'last_name' => $this->limpiarTexto(data_get($formData, 'payer.last_name')),
            'entity_type' => $this->limpiarTexto(data_get($formData, 'payer.entity_type')),
        ], fn ($v) => $v !== null);

        $identificacion = data_get($formData, 'payer.identification');
        if (is_array($identificacion) && ! empty($identificacion['number'])) {
            $payer['identification'] = [
                'type' => trim((string) ($identificacion['type'] ?? 'RFC')),
                'number' => trim((string) $identificacion['number']),
            ];
        }

        $address = data_get($formData, 'payer.address');
        if (is_array($address) && ! empty(array_filter($address))) {
            $payer['address'] = array_filter([
                'zip_code' => $this->limpiarTexto($address['zip_code'] ?? null),
                'street_name' => $this->limpiarTexto($address['street_name'] ?? null),
                'street_number' => isset($address['street_number']) && $address['street_number'] !== ''
                    ? (string) $address['street_number']
                    : null,
                'neighborhood' => $this->limpiarTexto($address['neighborhood'] ?? null),
                'city' => $this->limpiarTexto($address['city'] ?? null),
                'federal_unit' => $this->limpiarTexto($address['federal_unit'] ?? null),
            ], fn ($v) => $v !== null);
        }

        $payload = [
            'transaction_amount' => $montoReal,
            'description' => 'Licencia CoreReports - '.$licencia->nombre.' ('.$periodo.')',
            'payment_method_id' => $paymentMethodId,
            'payer' => $payer,
            'external_reference' => $referencia,
            'notification_url' => rtrim((string) config('app.url'), '/').'/api/v1/mercadopago/licencia-webhook',
            'statement_descriptor' => 'CoreReports',
            'metadata' => [
                'dependencia_id' => (int) $dependencia->id,
                'plan_id' => (int) $licencia->id,
                'periodo' => $periodo,
                'origen' => 'checkout_bricks',
            ],
        ];

        $cardToken = $this->limpiarTexto($formData['token'] ?? null);
        if ($cardToken !== null) {
            $payload['token'] = $cardToken;
            $payload['installments'] = max(1, (int) ($formData['installments'] ?? 1));
            if (! empty($formData['issuer_id'])) {
                $payload['issuer_id'] = (int) $formData['issuer_id'];
            }
        }

        MercadoPagoConfig::setAccessToken($token);
        $requestOptions = new RequestOptions;
        $requestOptions->setCustomHeaders(["x-idempotency-key: {$claveIdempotencia}"]);

        try {
            $payment = $this->crearPagoEnMercadoPago($payload, $requestOptions);
        } catch (MPApiException $e) {
            $apiResp = $e->getApiResponse();
            $content = $apiResp ? (array) $apiResp->getContent() : [];
            $causeDesc = data_get($content, 'cause.0.description');
            $mpMsg = (string) ($causeDesc ?: ($content['message'] ?? $e->getMessage()));

            Log::warning('Mercado Pago Bricks rechazó la creación del pago', [
                'dependencia_id' => $dependencia->id,
                'plan_id' => $licencia->id,
                'periodo' => $periodo,
                'status' => $apiResp?->getStatusCode(),
                'error' => $mpMsg,
            ]);

            throw new \RuntimeException('Mercado Pago no pudo procesar el pago: '.$mpMsg, 422, $e);
        }

        return $this->registrarResultado($dependencia, $licencia, $montoReal, $referencia, $payment);
    }

    /**
     * Envuelto en método protegido para facilitar mocking en pruebas unitarias/feature.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function crearPagoEnMercadoPago(array $payload, RequestOptions $requestOptions): object
    {
        return (new PaymentClient)->create($payload, $requestOptions);
    }

    /**
     * Registra la transacción en pagos_licencia y, si fue aprobada de inmediato,
     * activa la licencia de forma atómica e idempotente. Si es pendiente (efectivo/OXXO),
     * queda lista para activarse cuando llegue el Webhook de Mercado Pago.
     *
     * @return array<string, mixed>
     */
    private function registrarResultado(
        Dependencia $dependencia,
        Licencia $licencia,
        float $montoReal,
        string $referencia,
        object $payment,
    ): array {
        $paymentId = (string) ($payment->id ?? '');
        $status = (string) ($payment->status ?? 'pending');
        $statusDetail = (string) ($payment->status_detail ?? '');
        $ticketUrl = $payment->transaction_details->external_resource_url ?? null;

        $estadoLocal = match (true) {
            $status === 'approved' => 'aprobado',
            in_array($status, ['rejected', 'cancelled'], true) => $status,
            default => 'pendiente',
        };

        $pago = PagoLicencia::firstOrNew(['payment_id' => $paymentId]);
        $pago->fill([
            'dependencia_id' => $dependencia->id,
            'licencia_id' => $licencia->exists ? $licencia->id : $pago->licencia_id,
            'external_reference' => $referencia,
            'estado' => $estadoLocal,
            'metodo' => self::METODO,
            'monto' => $montoReal,
            'moneda' => 'MXN',
            'pagado_en' => $status === 'approved' ? ($pago->pagado_en ?? now()) : $pago->pagado_en,
        ])->save();

        $licenciaActivada = false;

        if ($status === 'approved') {
            $procesadoAhora = false;

            DB::transaction(function () use ($pago, $dependencia, $licencia, $montoReal, $paymentId, &$procesadoAhora): void {
                $bloqueado = PagoLicencia::whereKey($pago->id)->lockForUpdate()->first();

                if (! $bloqueado || $bloqueado->procesado_en !== null) {
                    return;
                }

                $this->licencias->activarLicencia(
                    $dependencia,
                    $licencia,
                    self::METODO,
                    $montoReal,
                    $paymentId,
                );

                $bloqueado->procesado_en = now();
                $bloqueado->save();
                $procesadoAhora = true;
            });

            $licenciaActivada = true;

            if ($procesadoAhora) {
                $this->correos->enviarPagoConfirmado(
                    $dependencia->fresh() ?? $dependencia,
                    $licencia,
                    $montoReal,
                    $paymentId,
                );
            }
        }

        $dependenciaActualizada = $dependencia->fresh() ?? $dependencia;

        return [
            'payment_id' => $paymentId,
            'status' => $status,
            'status_detail' => $statusDetail,
            'estado_local' => $estadoLocal,
            'external_reference' => $referencia,
            'monto' => $montoReal,
            'moneda' => 'MXN',
            'licencia_activada' => $licenciaActivada,
            'ticket_url' => is_string($ticketUrl) ? $ticketUrl : null,
            'mensaje' => self::MENSAJES_DETALLE[$statusDetail] ?? match ($status) {
                'approved' => '¡Pago aprobado! Tu licencia ya está activa.',
                'pending', 'in_process', 'authorized' => 'Pago pendiente de confirmación. Te notificaremos en cuanto se acredite.',
                default => 'El pago no pudo completarse. Puedes intentar con otro método.',
            },
            'licencia' => [
                'tipo_licencia' => $dependenciaActualizada->tipo_licencia,
                'fecha_expiracion' => $dependenciaActualizada->fecha_expiracion?->format('Y-m-d'),
                'limite_usuarios' => $dependenciaActualizada->limite_usuarios,
                'activa' => (bool) $dependenciaActualizada->activa,
            ],
        ];
    }

    /**
     * Crea una preferencia opcional para habilitar el botón de Cuenta Mercado Pago
     * dentro de Payment Brick. Si falla, devuelve null sin bloquear pagos con tarjeta o efectivo.
     */
    private function crearPreferenciaOpcionalParaWallet(
        string $token,
        Dependencia $dependencia,
        Licencia $licencia,
        string $periodo,
        float $monto,
        string $referencia,
        string $nombre,
        string $email,
        string $idempotencyKey,
    ): ?string {
        try {
            MercadoPagoConfig::setAccessToken($token);
            $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.url')), '/');

            $peticion = [
                'items' => [[
                    'id' => (string) $licencia->id,
                    'title' => $licencia->nombre.' — Licencia '.ucfirst($periodo),
                    'description' => 'Licencia CoreReports - '.$licencia->nombre,
                    'quantity' => 1,
                    'unit_price' => $monto,
                    'currency_id' => 'MXN',
                ]],
                'payer' => [
                    'name' => $nombre,
                    'email' => $email,
                ],
                'back_urls' => [
                    'success' => $frontendUrl.'/licencias/exito',
                    'failure' => $frontendUrl.'/licencias/error',
                    'pending' => $frontendUrl.'/licencias/pendiente',
                ],
                'auto_return' => 'approved',
                'external_reference' => $referencia,
                'notification_url' => rtrim((string) config('app.url'), '/').'/api/v1/mercadopago/licencia-webhook',
                'statement_descriptor' => 'CoreReports',
                'metadata' => [
                    'dependencia_id' => (int) $dependencia->id,
                    'plan_id' => (int) $licencia->id,
                    'periodo' => $periodo,
                    'origen' => 'checkout_bricks_wallet',
                ],
            ];

            $opts = new RequestOptions;
            $opts->setCustomHeaders(["x-idempotency-key: pref-{$idempotencyKey}"]);
            $preference = (new PreferenceClient)->create($peticion, $opts);

            return ! empty($preference->id) ? (string) $preference->id : null;
        } catch (\Throwable $e) {
            Log::info('Preferencia opcional de Wallet MP no creada; Payment Brick continuará con tarjeta y efectivo', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function normalizarIdempotencyKey(?string $key): string
    {
        $clean = trim((string) $key);
        if ($clean === '' || strlen($clean) > 120 || preg_match('/^[A-Za-z0-9._-]+$/', $clean) !== 1) {
            return (string) Str::uuid();
        }

        return $clean;
    }

    private function limpiarTexto(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $t = trim($value);

        return $t !== '' ? $t : null;
    }
}

