<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracionPago;
use App\Services\MercadoPagoCuentaService;
use App\Services\PayPalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Plataforma → Pagos: a qué cuenta de Mercado Pago entra el dinero de las
 * licencias. Solo SuperAdmin (middleware de la ruta).
 *
 * Mercado Pago deposita cada cobro en la cuenta dueña del Access Token. El
 * retiro a una tarjeta o cuenta bancaria (CLABE) se configura dentro de esa
 * cuenta de Mercado Pago; este sistema nunca guarda datos bancarios.
 */
class ConfiguracionPagosController extends Controller
{
    public function __construct(
        private MercadoPagoCuentaService $cuenta,
        private PayPalService $paypal,
    ) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->formatear()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ambiente' => ['required', Rule::in(ConfiguracionPago::AMBIENTES)],
            'pagos_habilitados' => 'required|boolean',
            'produccion.access_token' => 'nullable|string|max:300',
            'produccion.webhook_secret' => 'nullable|string|max:300',
            'pruebas.access_token' => 'nullable|string|max:300',
            'pruebas.webhook_secret' => 'nullable|string|max:300',
            'produccion.public_key' => 'nullable|string|max:200',
            'pruebas.public_key' => 'nullable|string|max:200',
            'paypal_habilitado' => 'sometimes|boolean',
            'paypal.produccion.client_id' => 'nullable|string|max:200',
            'paypal.produccion.secret' => 'nullable|string|max:200',
            'paypal.pruebas.client_id' => 'nullable|string|max:200',
            'paypal.pruebas.secret' => 'nullable|string|max:200',
            'password_actual' => 'required|string',
        ], [
            'password_actual.required' => 'Escribe tu contraseña de administrador para guardar.',
        ]);

        $usuario = $this->usuario($request);
        if (! Hash::check($data['password_actual'], (string) $usuario->password)) {
            return response()->json([
                'message' => 'La contraseña de administrador no es correcta.',
                'errors' => ['password_actual' => ['La contraseña de administrador no es correcta.']],
            ], 422);
        }

        $config = $this->cuenta->obtenerOCrear();
        $cambios = [
            'ambiente' => $data['ambiente'],
            'pagos_habilitados' => (bool) $data['pagos_habilitados'],
            'actualizado_por' => $usuario->id,
        ];

        foreach (ConfiguracionPago::AMBIENTES as $ambiente) {
            $token = trim((string) data_get($data, "{$ambiente}.access_token", ''));
            $secreto = trim((string) data_get($data, "{$ambiente}.webhook_secret", ''));

            // Campo vacío = conservar el valor guardado.
            if ($token !== '') {
                try {
                    // Se confirma con Mercado Pago de quién es el token: esa es la
                    // cuenta a la que entrará el dinero.
                    $datosCuenta = $this->cuenta->consultarCuenta($token);
                } catch (\Throwable $e) {
                    return response()->json([
                        'message' => "Access Token de {$this->etiqueta($ambiente)}: ".$e->getMessage(),
                        'errors' => ["{$ambiente}.access_token" => [$e->getMessage()]],
                    ], 422);
                }

                $cambios["access_token_{$ambiente}"] = $token;
                $cambios["collector_id_{$ambiente}"] = $datosCuenta['id'];
                $cambios["cuenta_{$ambiente}"] = $datosCuenta + ['verificada_en' => now()->toIso8601String()];
            }

            if ($secreto !== '') {
                $cambios["webhook_secret_{$ambiente}"] = $secreto;
            }

            // Public Key (no es secreta): la usa el formulario de tarjeta.
            $publicKey = trim((string) data_get($data, "{$ambiente}.public_key", ''));
            if ($publicKey !== '') {
                if (! $this->cuenta->publicKeyValida($publicKey)) {
                    return response()->json([
                        'message' => "Public Key de {$this->etiqueta($ambiente)}: Mercado Pago no la reconoce.",
                        'errors' => ["{$ambiente}.public_key" => ['Public Key no válida.']],
                    ], 422);
                }
                $cambios["public_key_{$ambiente}"] = $publicKey;
            }
        }

        // PayPal: el dinero entra a la cuenta dueña de la app (Client ID).
        if (array_key_exists('paypal_habilitado', $data)) {
            $cambios['paypal_habilitado'] = (bool) $data['paypal_habilitado'];
        }

        foreach (ConfiguracionPago::AMBIENTES as $ambiente) {
            $nuevoId = trim((string) data_get($data, "paypal.{$ambiente}.client_id", ''));
            $nuevoSecret = trim((string) data_get($data, "paypal.{$ambiente}.secret", ''));

            if ($nuevoId === '' && $nuevoSecret === '') {
                continue; // vacío = conservar
            }

            $clientId = $nuevoId !== '' ? $nuevoId : (string) $config->{"paypal_client_id_{$ambiente}"};
            $secret = $nuevoSecret !== '' ? $nuevoSecret : (string) $config->{"paypal_secret_{$ambiente}"};

            if ($clientId === '' || $secret === '') {
                return response()->json([
                    'message' => "PayPal de {$this->etiqueta($ambiente)}: escribe el Client ID y el Secret.",
                    'errors' => ["paypal.{$ambiente}.secret" => ['Faltan credenciales.']],
                ], 422);
            }

            try {
                $cuentaPayPal = $this->paypal->consultarCuenta($clientId, $secret, $ambiente);
            } catch (\Throwable $e) {
                return response()->json([
                    'message' => "PayPal de {$this->etiqueta($ambiente)}: ".$e->getMessage(),
                    'errors' => ["paypal.{$ambiente}.client_id" => [$e->getMessage()]],
                ], 422);
            }

            $cambios["paypal_client_id_{$ambiente}"] = $clientId;
            $cambios["paypal_secret_{$ambiente}"] = $secret;
            $cambios["paypal_cuenta_{$ambiente}"] = $cuentaPayPal + ['verificada_en' => now()->toIso8601String()];
        }

        $config->fill($cambios);

        if ($config->paypal_habilitado
            && ((string) $config->{'paypal_client_id_'.$config->ambiente} === '' || (string) $config->{'paypal_secret_'.$config->ambiente} === '')) {
            return response()->json([
                'message' => "Para habilitar PayPal en {$this->etiqueta($config->ambiente)} agrega su Client ID y Secret.",
                'errors' => ["paypal.{$config->ambiente}.client_id" => ['Faltan credenciales de PayPal.']],
            ], 422);
        }

        // No se puede activar un ambiente sin token (en producción vale el del .env).
        $tokenActivo = (string) $config->{'access_token_'.$config->ambiente};
        if ($config->pagos_habilitados && $tokenActivo === ''
            && ! ($config->ambiente === 'produccion' && config('services.mercadopago.token'))) {
            return response()->json([
                'message' => "Para habilitar pagos en {$this->etiqueta($config->ambiente)} agrega su Access Token.",
                'errors' => ["{$config->ambiente}.access_token" => ['Falta el Access Token.']],
            ], 422);
        }

        $config->save();
        $this->cuenta->olvidar();

        Log::info('Configuración de pagos actualizada', [
            'usuario_id' => $usuario->id,
            'ambiente' => $config->ambiente,
            'pagos_habilitados' => $config->pagos_habilitados,
        ]);

        return response()->json([
            'message' => 'Configuración de pagos guardada.',
            'data' => $this->formatear(),
        ]);
    }

    /** Prueba la pasarela del ambiente activo y muestra a qué cuenta entra el dinero. */
    public function probar(Request $request): JsonResponse
    {
        if ($request->input('pasarela') === 'paypal') {
            return $this->probarPayPal();
        }

        $token = $this->cuenta->token();

        if ($token === '') {
            return response()->json(['message' => 'No hay Access Token para el ambiente activo.'], 422);
        }

        try {
            $datos = $this->cuenta->consultarCuenta($token);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $config = $this->cuenta->configuracion();
        $ambiente = $this->cuenta->ambiente();
        $esperado = $this->cuenta->collectorId();

        if ($config && (string) $config->{'access_token_'.$ambiente} !== '') {
            $config->forceFill(["cuenta_{$ambiente}" => $datos + ['verificada_en' => now()->toIso8601String()]])->save();
        }

        return response()->json([
            'message' => 'Conexión con Mercado Pago correcta.',
            'data' => [
                'ambiente' => $ambiente,
                'cuenta' => $datos,
                'coincide_collector' => $esperado === null || $esperado === $datos['id'],
                'origen' => $config && (string) $config->{'access_token_'.$ambiente} !== '' ? 'panel' : 'env',
            ],
        ]);
    }

    private function probarPayPal(): JsonResponse
    {
        $ambiente = $this->cuenta->ambiente();
        [$clientId, $secret] = $this->paypal->credenciales($ambiente);

        if ($clientId === '' || $secret === '') {
            return response()->json(['message' => 'No hay credenciales de PayPal para el ambiente activo.'], 422);
        }

        try {
            $datos = $this->paypal->consultarCuenta($clientId, $secret, $ambiente);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->cuenta->configuracion()?->forceFill([
            "paypal_cuenta_{$ambiente}" => $datos + ['verificada_en' => now()->toIso8601String()],
        ])->save();

        return response()->json([
            'message' => 'Conexión con PayPal correcta.',
            'data' => ['ambiente' => $ambiente, 'pasarela' => 'paypal', 'cuenta' => $datos],
        ]);
    }

    /** @return array<string, mixed> */
    private function formatear(): array
    {
        $config = $this->cuenta->configuracion();
        $ambientes = [];

        foreach (ConfiguracionPago::AMBIENTES as $ambiente) {
            $ambientes[$ambiente] = [
                'tiene_access_token' => $config !== null && (string) $config->{'access_token_'.$ambiente} !== '',
                'tiene_webhook_secret' => $config !== null && (string) $config->{'webhook_secret_'.$ambiente} !== '',
                'public_key' => $config?->{'public_key_'.$ambiente},
                'collector_id' => $config?->{'collector_id_'.$ambiente},
                'cuenta' => $config?->{'cuenta_'.$ambiente},
            ];
        }

        $paypal = [];
        foreach (ConfiguracionPago::AMBIENTES as $ambiente) {
            $clientId = (string) ($config?->{'paypal_client_id_'.$ambiente} ?? '');
            $paypal[$ambiente] = [
                'tiene_client_id' => $clientId !== '',
                'tiene_secret' => $config !== null && (string) $config->{'paypal_secret_'.$ambiente} !== '',
                // El Client ID no es secreto, pero se muestra recortado.
                'client_id_final' => $clientId !== '' ? '…'.substr($clientId, -6) : null,
                'cuenta' => $config?->{'paypal_cuenta_'.$ambiente},
            ];
        }

        return [
            'ambiente' => $this->cuenta->ambiente(),
            'paypal' => [
                'habilitado' => (bool) $config?->paypal_habilitado,
                'disponible' => $this->paypal->habilitado(),
                'ambientes' => $paypal,
            ],
            'pagos_habilitados' => $config ? (bool) $config->pagos_habilitados : (bool) config('services.mercadopago.token'),
            'pagos_disponibles' => $this->cuenta->habilitado(),
            'tarjeta_disponible' => $this->cuenta->habilitado() && $this->cuenta->publicKey() !== '',
            'public_key_env_configurada' => (bool) config('services.mercadopago.public_key'),
            'token_env_configurado' => (bool) config('services.mercadopago.token'),
            'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/mercadopago/licencia-webhook',
            'ambientes' => $ambientes,
            'actualizado_en' => $config?->updated_at?->toIso8601String(),
        ];
    }

    private function etiqueta(string $ambiente): string
    {
        return $ambiente === 'pruebas' ? 'pruebas' : 'producción';
    }
}
