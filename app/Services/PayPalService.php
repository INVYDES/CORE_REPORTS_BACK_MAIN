<?php

namespace App\Services;

use App\Models\ConfiguracionPago;
use App\Models\Dependencia;
use App\Models\Licencia;
use App\Models\PagoLicencia;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * PayPal (Orders v2): el cliente aprueba la orden en PayPal y al regresar se
 * captura el cobro. El dinero entra a la cuenta PayPal dueña de la app (Client ID).
 * Comparte el ambiente activo de Plataforma → Pagos: producción = PayPal real,
 * pruebas = sandbox.
 */
class PayPalService
{
    private const URL_PRODUCCION = 'https://api-m.paypal.com';

    private const URL_PRUEBAS = 'https://api-m.sandbox.paypal.com';

    public function __construct(private MercadoPagoCuentaService $config) {}

    public function ambiente(): string
    {
        return $this->config->ambiente();
    }

    private function configuracion(): ?ConfiguracionPago
    {
        return $this->config->configuracion();
    }

    public function baseUrl(?string $ambiente = null): string
    {
        return ($ambiente ?? $this->ambiente()) === 'pruebas' ? self::URL_PRUEBAS : self::URL_PRODUCCION;
    }

    /** @return array{0: string, 1: string} [client_id, secret] del ambiente */
    public function credenciales(?string $ambiente = null): array
    {
        $ambiente ??= $this->ambiente();
        $config = $this->configuracion();

        return [
            (string) ($config?->{'paypal_client_id_'.$ambiente} ?? ''),
            (string) ($config?->{'paypal_secret_'.$ambiente} ?? ''),
        ];
    }

    public function habilitado(): bool
    {
        [$id, $secret] = $this->credenciales();

        return (bool) $this->configuracion()?->paypal_habilitado && $id !== '' && $secret !== '';
    }

    /** Token OAuth de la app. Lanza excepción si las credenciales no sirven. */
    public function tokenAcceso(?string $clientId = null, ?string $secret = null, ?string $ambiente = null): string
    {
        if ($clientId === null || $secret === null) {
            [$clientId, $secret] = $this->credenciales($ambiente);
        }

        if ($clientId === '' || $secret === '') {
            throw new \RuntimeException('PayPal no está configurado. Agrega el Client ID y el Secret en Plataforma → Pagos.');
        }

        $respuesta = Http::asForm()
            ->withBasicAuth($clientId, $secret)
            ->acceptJson()
            ->timeout(15)
            ->post($this->baseUrl($ambiente).'/v1/oauth2/token', ['grant_type' => 'client_credentials']);

        if ($respuesta->status() === 401) {
            throw new \RuntimeException('PayPal rechazó el Client ID o el Secret. Revisa que sean del ambiente correcto.');
        }

        if (! $respuesta->successful() || ! $respuesta->json('access_token')) {
            throw new \RuntimeException('No se pudo conectar con PayPal (HTTP '.$respuesta->status().').');
        }

        return (string) $respuesta->json('access_token');
    }

    /**
     * Crea la orden y el registro pendiente.
     *
     * @return array{url: string, orden_id: string}
     */
    public function crearOrden(Dependencia $dependencia, Licencia $licencia, float $precio): array
    {
        $token = $this->tokenAcceso();
        $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.url')), '/');
        $referencia = 'CS-'.$licencia->id.'-'.$dependencia->id;

        $respuesta = Http::withToken($token)
            ->acceptJson()
            ->timeout(20)
            ->withHeaders(['Prefer' => 'return=representation'])
            ->post($this->baseUrl().'/v2/checkout/orders', [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'reference_id' => $referencia,
                    'custom_id' => $referencia,
                    'description' => 'Licencia CsRecords - '.$licencia->nombre,
                    'amount' => [
                        'currency_code' => 'MXN',
                        'value' => number_format($precio, 2, '.', ''),
                    ],
                ]],
                'payment_source' => [
                    'paypal' => [
                        'experience_context' => [
                            'brand_name' => 'CsRecords',
                            'locale' => 'es-MX',
                            'shipping_preference' => 'NO_SHIPPING',
                            'user_action' => 'PAY_NOW',
                            'return_url' => $frontendUrl.'/licencias/exito?pasarela=paypal',
                            'cancel_url' => $frontendUrl.'/licencias/error?pasarela=paypal',
                        ],
                    ],
                ],
            ]);

        $this->exigirExito($respuesta, 'crear la orden');

        $ordenId = (string) $respuesta->json('id');
        $url = collect($respuesta->json('links', []))
            ->first(fn ($l) => in_array($l['rel'] ?? '', ['payer-action', 'approve'], true))['href'] ?? null;

        if ($ordenId === '' || ! $url) {
            throw new \RuntimeException('PayPal no devolvió el enlace de pago.');
        }

        PagoLicencia::create([
            'dependencia_id' => $dependencia->id,
            'licencia_id' => $licencia->exists ? $licencia->id : null,
            'preferencia_id' => $ordenId,
            'external_reference' => $referencia,
            'estado' => 'pendiente',
            'metodo' => 'paypal',
            'monto' => $precio,
            'moneda' => 'MXN',
        ]);

        return ['url' => (string) $url, 'orden_id' => $ordenId];
    }

    /**
     * Captura una orden aprobada (idempotente). Devuelve la orden ya capturada.
     *
     * @return array<string, mixed>
     */
    public function capturarOrden(string $ordenId): array
    {
        $token = $this->tokenAcceso();

        $respuesta = Http::withToken($token)
            ->acceptJson()
            ->timeout(20)
            // Misma clave de idempotencia: reintentos no cobran dos veces.
            ->withHeaders(['PayPal-Request-Id' => 'cs-capture-'.$ordenId, 'Prefer' => 'return=representation'])
            ->withBody('{}', 'application/json')
            ->post($this->baseUrl().'/v2/checkout/orders/'.rawurlencode($ordenId).'/capture');

        // Ya capturada antes (p. ej. doble clic o recarga): se consulta la orden.
        if ($respuesta->status() === 422 && str_contains((string) $respuesta->body(), 'ORDER_ALREADY_CAPTURED')) {
            $respuesta = Http::withToken($token)->acceptJson()->timeout(20)
                ->get($this->baseUrl().'/v2/checkout/orders/'.rawurlencode($ordenId));
        }

        $this->exigirExito($respuesta, 'capturar el pago');

        return (array) $respuesta->json();
    }

    /**
     * Cuenta PayPal que recibe el dinero: se crea una orden de prueba (no se
     * cobra; PayPal la descarta si nadie la aprueba) para leer el beneficiario.
     *
     * @return array{email: ?string, merchant_id: ?string}
     */
    public function consultarCuenta(string $clientId, string $secret, string $ambiente): array
    {
        $token = $this->tokenAcceso($clientId, $secret, $ambiente);

        $respuesta = Http::withToken($token)
            ->acceptJson()
            ->timeout(20)
            ->withHeaders(['Prefer' => 'return=representation'])
            ->post($this->baseUrl($ambiente).'/v2/checkout/orders', [
                'intent' => 'CAPTURE',
                'purchase_units' => [[
                    'description' => 'Verificación de cuenta CsRecords (no se cobra)',
                    'amount' => ['currency_code' => 'MXN', 'value' => '1.00'],
                ]],
            ]);

        $this->exigirExito($respuesta, 'verificar la cuenta');

        return [
            'email' => $respuesta->json('purchase_units.0.payee.email_address'),
            'merchant_id' => $respuesta->json('purchase_units.0.payee.merchant_id'),
        ];
    }

    private function exigirExito(Response $respuesta, string $accion): void
    {
        if ($respuesta->successful()) {
            return;
        }

        $detalle = $respuesta->json('details.0.description') ?? $respuesta->json('message') ?? 'HTTP '.$respuesta->status();

        throw new \RuntimeException("PayPal no pudo {$accion}: {$detalle}");
    }
}
