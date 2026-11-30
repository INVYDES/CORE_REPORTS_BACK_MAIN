<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConfigPanelToken;
use App\Models\ConfigPanelUsuario;
use App\Services\PlataformaConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ConfigPanelController extends Controller
{
    public function __construct(private PlataformaConfigService $configService) {}

    /**
     * Indica si el panel requiere completar el alta con el acceso inicial de un solo uso.
     */
    public function estado(): JsonResponse
    {
        if (! $this->asegurarTablas()) {
            return response()->json([
                'success' => false,
                'message' => 'El módulo de configuraciones aún no está migrado en la base de datos.',
                'requiere_configuracion_inicial' => false,
                'migracion_pendiente' => true,
            ], 503);
        }

        $tienePermanente = $this->existeUsuarioPermanente();
        $setupUser = null;

        if (! $tienePermanente) {
            $inicial = $this->asegurarUsuarioInicial();
            if ($inicial && $inicial->activo && $inicial->usado_en === null) {
                $setupUser = $inicial->usuario;
            }
        }

        return response()->json([
            'success' => true,
            'requiere_configuracion_inicial' => ! $tienePermanente,
            'usuario_inicial_disponible' => ! $tienePermanente && $setupUser !== null,
        ]);
    }

    /**
     * Inicio de sesión independiente del panel de configuraciones.
     * - Si aún no existe usuario definitivo: valida el usuario de un solo uso y emite token de setup.
     * - Si ya existe usuario definitivo: valida contra los usuarios definitivos (el de un solo uso ya no sirve).
     */
    public function login(Request $request): JsonResponse
    {
        if (! $this->asegurarTablas()) {
            return response()->json([
                'success' => false,
                'message' => 'El módulo de configuraciones aún no está migrado en la base de datos.',
            ], 503);
        }

        $data = $request->validate([
            'usuario' => 'required|string|max:120',
            'password' => 'required|string|max:200',
        ]);

        $identificador = trim($data['usuario']);
        $password = (string) $data['password'];

        // Limpieza oportunista de tokens vencidos
        ConfigPanelToken::where('expires_at', '<', now())->delete();

        if (! $this->existeUsuarioPermanente()) {
            $inicial = $this->asegurarUsuarioInicial();

            if (! $inicial || ! $inicial->activo || $inicial->usado_en !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'El acceso inicial de un solo uso ya no está disponible.',
                ], 403);
            }

            if (mb_strtolower($inicial->usuario) !== mb_strtolower($identificador)
                || ! Hash::check($password, $inicial->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Credenciales de acceso inicial incorrectas.',
                ], 401);
            }

            $ttl = max(5, (int) config('config_panel.setup_token_ttl_minutes', 15));
            [$plainToken, $tokenModel] = $this->emitirToken($inicial, ConfigPanelToken::TIPO_SETUP, $ttl, $request);

            return response()->json([
                'success' => true,
                'requiere_cambio_inicial' => true,
                'setup_token' => $plainToken,
                'expires_at' => $tokenModel->expires_at->toIso8601String(),
                'message' => 'Acceso inicial validado. Crea ahora tu usuario y contraseña definitivos.',
            ]);
        }

        $usuario = ConfigPanelUsuario::query()
            ->where('es_un_solo_uso', false)
            ->where('activo', true)
            ->whereRaw('LOWER(usuario) = ?', [mb_strtolower($identificador)])
            ->first();

        if (! $usuario || ! Hash::check($password, $usuario->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Usuario o contraseña incorrectos.',
            ], 401);
        }

        $usuario->forceFill(['ultimo_acceso' => now()])->save();

        $ttl = max(30, (int) config('config_panel.token_ttl_minutes', 480));
        [$plainToken, $tokenModel] = $this->emitirToken($usuario, ConfigPanelToken::TIPO_SESSION, $ttl, $request);

        return response()->json([
            'success' => true,
            'requiere_cambio_inicial' => false,
            'token' => $plainToken,
            'expires_at' => $tokenModel->expires_at->toIso8601String(),
            'usuario' => $this->formatearUsuario($usuario),
        ]);
    }

    /**
     * Paso 2 del acceso inicial: crea el usuario y contraseña definitivos e invalida
     * permanentemente el usuario de un solo uso.
     */
    public function completarRegistroInicial(Request $request): JsonResponse
    {
        /** @var ConfigPanelUsuario $usuarioSetup */
        $usuarioSetup = $request->attributes->get('config_panel_usuario');

        $data = $request->validate([
            'usuario' => [
                'required',
                'string',
                'min:3',
                'max:120',
                'regex:/^[A-Za-z0-9._@+-]+$/',
            ],
            'nombre' => 'nullable|string|max:150',
            'password' => 'required|string|min:8|max:120|confirmed',
        ], [
            'usuario.regex' => 'El usuario solo puede contener letras, números y los símbolos . _ @ + -',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación de contraseña no coincide.',
        ]);

        $nuevoUsuarioStr = trim($data['usuario']);

        $resultado = DB::transaction(function () use ($usuarioSetup, $nuevoUsuarioStr, $data, $request): array {
            // Bloquear para evitar condiciones de carrera si dos pestañas envían al mismo tiempo
            $yaExistePermanente = ConfigPanelUsuario::where('es_un_solo_uso', false)
                ->lockForUpdate()
                ->exists();

            if ($yaExistePermanente) {
                return ['error' => 'Ya existe un usuario definitivo configurado.', 'status' => 409];
            }

            $setupFresco = ConfigPanelUsuario::whereKey($usuarioSetup->id)->lockForUpdate()->first();
            if (! $setupFresco || ! $setupFresco->es_un_solo_uso || ! $setupFresco->activo || $setupFresco->usado_en !== null) {
                return ['error' => 'El acceso inicial de un solo uso ya fue consumido.', 'status' => 403];
            }

            // Invalidar permanentemente el usuario de un solo uso y liberar su nombre si el nuevo coincide
            $nombreArchivado = '_consumido_'.$setupFresco->id.'_'.mb_substr($setupFresco->usuario, 0, 80);
            $setupFresco->forceFill([
                'usuario' => $nombreArchivado,
                'activo' => false,
                'usado_en' => now(),
            ])->save();

            // Revocar todos los tokens de setup
            ConfigPanelToken::where('tipo', ConfigPanelToken::TIPO_SETUP)->delete();

            // Invalidar cualquier otro registro de un solo uso por seguridad
            ConfigPanelUsuario::where('es_un_solo_uso', true)
                ->whereNull('usado_en')
                ->update(['activo' => false, 'usado_en' => now()]);

            $permanente = ConfigPanelUsuario::create([
                'usuario' => $nuevoUsuarioStr,
                'nombre' => isset($data['nombre']) && trim((string) $data['nombre']) !== ''
                    ? trim((string) $data['nombre'])
                    : $nuevoUsuarioStr,
                'password' => Hash::make($data['password']),
                'es_un_solo_uso' => false,
                'activo' => true,
                'ultimo_acceso' => now(),
            ]);

            $ttl = max(30, (int) config('config_panel.token_ttl_minutes', 480));
            [$plainToken, $tokenModel] = $this->emitirToken($permanente, ConfigPanelToken::TIPO_SESSION, $ttl, $request);

            return [
                'usuario' => $permanente,
                'token' => $plainToken,
                'expires_at' => $tokenModel->expires_at->toIso8601String(),
            ];
        });

        if (isset($resultado['error'])) {
            return response()->json([
                'success' => false,
                'message' => $resultado['error'],
            ], (int) $resultado['status']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Usuario definitivo creado. El acceso temporal de un solo uso fue invalidado permanentemente.',
            'token' => $resultado['token'],
            'expires_at' => $resultado['expires_at'],
            'usuario' => $this->formatearUsuario($resultado['usuario']),
        ], 201);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var ConfigPanelUsuario $usuario */
        $usuario = $request->attributes->get('config_panel_usuario');

        return response()->json([
            'success' => true,
            'usuario' => $this->formatearUsuario($usuario),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var ConfigPanelToken|null $token */
        $token = $request->attributes->get('config_panel_token');
        $token?->delete();

        return response()->json([
            'success' => true,
            'message' => 'Sesión cerrada correctamente.',
        ]);
    }

    public function cambiarPassword(Request $request): JsonResponse
    {
        /** @var ConfigPanelUsuario $usuario */
        $usuario = $request->attributes->get('config_panel_usuario');
        /** @var ConfigPanelToken|null $tokenActual */
        $tokenActual = $request->attributes->get('config_panel_token');

        $data = $request->validate([
            'password_actual' => 'required|string|max:200',
            'password' => 'required|string|min:8|max:120|confirmed',
        ], [
            'password.min' => 'La nueva contraseña debe tener al menos 8 caracteres.',
            'password.confirmed' => 'La confirmación de la nueva contraseña no coincide.',
        ]);

        if (! Hash::check($data['password_actual'], $usuario->password)) {
            return response()->json([
                'success' => false,
                'message' => 'La contraseña actual es incorrecta.',
            ], 422);
        }

        $usuario->forceFill([
            'password' => Hash::make($data['password']),
        ])->save();

        // Revocar otras sesiones activas distintas a la actual
        ConfigPanelToken::where('config_panel_usuario_id', $usuario->id)
            ->when($tokenActual, fn ($q) => $q->where('id', '!=', $tokenActual->id))
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Contraseña actualizada correctamente.',
        ]);
    }

    public function obtenerConfiguracion(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->configService->obtenerParaPanel(),
        ]);
    }

    public function guardarPagos(Request $request): JsonResponse
    {
        /** @var ConfigPanelUsuario $usuario */
        $usuario = $request->attributes->get('config_panel_usuario');

        $data = $request->validate([
            'mercadopago_activo' => 'required|boolean',
            'use_checkout_bricks' => 'sometimes|boolean',
            'mercadopago_modo' => ['required', 'string', Rule::in(['produccion', 'sandbox'])],
            'mercadopago_public_key' => 'nullable|string|max:255',
            'mercadopago_access_token' => 'nullable|string|max:500',
            'mercadopago_webhook_secret' => 'nullable|string|max:500',
            'limpiar_access_token' => 'sometimes|boolean',
            'limpiar_webhook_secret' => 'sometimes|boolean',
        ]);

        if (! empty($data['use_checkout_bricks'])) {
            $publicKeyNueva = trim((string) ($data['mercadopago_public_key'] ?? ''));
            $publicKeyGuardada = (string) ($this->configService->obtenerValorDescifrado('mercadopago_public_key') ?: config('services.mercadopago.public_key', ''));
            if ($publicKeyNueva === '' && $publicKeyGuardada === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Para activar Checkout Bricks debes configurar una Public Key de Mercado Pago.',
                ], 422);
            }
        }

        if ($data['mercadopago_activo']) {
            $tokenNuevo = trim((string) ($data['mercadopago_access_token'] ?? ''));
            $limpiar = ! empty($data['limpiar_access_token']);
            $tokenGuardado = $this->configService->obtenerValorDescifrado('mercadopago_access_token', '');

            if ($tokenNuevo === '' && ($limpiar || $tokenGuardado === '')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Para activar Mercado Pago debes ingresar un Access Token válido.',
                ], 422);
            }
        }

        $this->configService->guardarPagos($data, $usuario->usuario);

        return response()->json([
            'success' => true,
            'message' => 'Configuración de pagos (Mercado Pago) guardada correctamente.',
            'data' => $this->configService->obtenerParaPanel(),
        ]);
    }

    /**
     * Valida en vivo el Access Token contra la API de Mercado Pago (/users/me).
     */
    public function probarPagos(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mercadopago_access_token' => 'nullable|string|max:500',
        ]);

        $token = trim((string) ($data['mercadopago_access_token'] ?? ''));
        if ($token === '') {
            $token = (string) ($this->configService->obtenerValorDescifrado('mercadopago_access_token')
                ?: config('services.mercadopago.token')
                ?: '');
        }

        if ($token === '') {
            return response()->json([
                'success' => false,
                'message' => 'No hay Access Token de Mercado Pago configurado para probar.',
            ], 422);
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(12)
                ->get('https://api.mercadopago.com/users/me');

            if (! $response->successful()) {
                $mpError = $response->json('message') ?: 'Credenciales rechazadas por Mercado Pago.';

                return response()->json([
                    'success' => false,
                    'message' => 'Error al validar con Mercado Pago (HTTP '.$response->status().'): '.$mpError,
                ], 422);
            }

            $body = $response->json() ?? [];
            $esPrueba = str_starts_with($token, 'TEST-');

            return response()->json([
                'success' => true,
                'message' => 'Conexión con Mercado Pago verificada correctamente.',
                'cuenta' => [
                    'id' => $body['id'] ?? null,
                    'nickname' => $body['nickname'] ?? null,
                    'email' => $body['email'] ?? null,
                    'site_id' => $body['site_id'] ?? null,
                    'entorno' => $esPrueba ? 'sandbox' : 'produccion',
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Error probando conexión de Mercado Pago', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo conectar con Mercado Pago: '.$e->getMessage(),
            ], 422);
        }
    }

    public function guardarCorreo(Request $request): JsonResponse
    {
        /** @var ConfigPanelUsuario $usuario */
        $usuario = $request->attributes->get('config_panel_usuario');

        $data = $request->validate([
            'mail_activo' => 'required|boolean',
            'mail_host' => 'nullable|string|max:255',
            'mail_port' => 'nullable|integer|min:1|max:65535',
            'mail_encryption' => ['nullable', 'string', Rule::in(['tls', 'ssl', 'none'])],
            'mail_username' => 'nullable|string|max:255',
            'mail_password' => 'nullable|string|max:500',
            'limpiar_mail_password' => 'sometimes|boolean',
            'mail_from_address' => 'nullable|email|max:255',
            'mail_from_name' => 'nullable|string|max:150',
            'correo_verificacion_obligatoria' => 'sometimes|boolean',
            'correo_tipos_habilitados' => 'sometimes|array',
            'correo_tipos_habilitados.*' => ['string', Rule::in(PlataformaConfigService::TIPOS_CORREO_VALIDOS)],
            'correo_codigo_expiracion_minutos' => 'sometimes|integer|min:5|max:1440',
            'correo_reenvio_segundos' => 'sometimes|integer|min:10|max:600',
            'correo_max_intentos_codigo' => 'sometimes|integer|min:1|max:20',
        ]);

        if ($data['mail_activo']) {
            $host = trim((string) ($data['mail_host'] ?? ''));
            $username = trim((string) ($data['mail_username'] ?? ''));
            $from = trim((string) ($data['mail_from_address'] ?? ''));
            $passNueva = trim((string) ($data['mail_password'] ?? ''));
            $limpiar = ! empty($data['limpiar_mail_password']);
            $passGuardada = (string) ($this->configService->obtenerValorDescifrado('mail_password') ?? '');

            if ($host === '' || $username === '' || $from === '') {
                return response()->json([
                    'success' => false,
                    'message' => 'Para activar el correo de plataforma debes llenar Host SMTP, Usuario y Correo remitente.',
                ], 422);
            }

            if ($passNueva === '' && ($limpiar || $passGuardada === '')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Debes ingresar la contraseña SMTP antes de activar el servicio de correo.',
                ], 422);
            }

            $portCheck = (int) ($data['mail_port'] ?? 587);
            $errorRed = $this->validarDestinoSmtpSeguro($host, $portCheck ?: 587);
            if ($errorRed !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $errorRed,
                ], 422);
            }
        } elseif (! empty($data['mail_host'])) {
            $errorRed = $this->validarDestinoSmtpSeguro(trim((string) $data['mail_host']), (int) ($data['mail_port'] ?? 587) ?: 587);
            if ($errorRed !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $errorRed,
                ], 422);
            }
        }

        $this->configService->guardarCorreo($data, $usuario->usuario);

        return response()->json([
            'success' => true,
            'message' => 'Configuración de correo de la plataforma guardada correctamente.',
            'data' => $this->configService->obtenerParaPanel(),
        ]);
    }

    /**
     * Envía un correo de prueba con los datos enviados en el formulario (o los guardados).
     */
    public function probarCorreo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'destinatario' => 'required|email|max:255',
            'mail_host' => 'nullable|string|max:255',
            'mail_port' => 'nullable|integer|min:1|max:65535',
            'mail_encryption' => ['nullable', 'string', Rule::in(['tls', 'ssl', 'none'])],
            'mail_username' => 'nullable|string|max:255',
            'mail_password' => 'nullable|string|max:500',
            'mail_from_address' => 'nullable|email|max:255',
            'mail_from_name' => 'nullable|string|max:150',
        ]);

        $host = trim((string) ($data['mail_host'] ?? ''))
            ?: (string) ($this->configService->obtenerValorDescifrado('mail_host') ?: config('mail.mailers.smtp.host', ''));
        $port = (int) ($data['mail_port'] ?? 0)
            ?: (int) ($this->configService->obtenerValorDescifrado('mail_port') ?: config('mail.mailers.smtp.port', 587));
        $enc = strtolower(trim((string) ($data['mail_encryption'] ?? '')))
            ?: strtolower((string) ($this->configService->obtenerValorDescifrado('mail_encryption') ?: 'tls'));
        $username = trim((string) ($data['mail_username'] ?? ''))
            ?: (string) ($this->configService->obtenerValorDescifrado('mail_username') ?: config('mail.mailers.smtp.username', ''));
        $password = trim((string) ($data['mail_password'] ?? ''));
        if ($password === '') {
            $password = (string) ($this->configService->obtenerValorDescifrado('mail_password')
                ?: config('mail.mailers.smtp.password', ''));
        }
        $fromAddress = trim((string) ($data['mail_from_address'] ?? ''))
            ?: (string) ($this->configService->obtenerValorDescifrado('mail_from_address') ?: config('mail.from.address', $username));
        $fromName = trim((string) ($data['mail_from_name'] ?? ''))
            ?: (string) ($this->configService->obtenerValorDescifrado('mail_from_name') ?: config('mail.from.name', 'CoreReports'));

        if ($host === '' || $username === '' || $password === '' || $fromAddress === '') {
            return response()->json([
                'success' => false,
                'message' => 'Faltan datos SMTP (Host, Usuario, Contraseña o Correo remitente) para enviar la prueba.',
            ], 422);
        }

        $errorRed = $this->validarDestinoSmtpSeguro($host, $port ?: 587);
        if ($errorRed !== null) {
            return response()->json([
                'success' => false,
                'message' => $errorRed,
            ], 422);
        }

        $mailerName = 'plataforma_smtp_test';
        $scheme = $enc === 'ssl' ? 'smtps' : 'smtp';

        config([
            "mail.mailers.{$mailerName}" => [
                'transport' => 'smtp',
                'scheme' => $scheme,
                'host' => $host,
                'port' => $port,
                'encryption' => in_array($enc, ['tls', 'ssl'], true) ? $enc : null,
                'username' => $username,
                'password' => $password,
                'timeout' => 15,
            ],
        ]);

        try {
            Mail::purge($mailerName);
        } catch (\Throwable) {
            // Ignorar si no estaba instanciado
        }

        $destinatario = trim($data['destinatario']);

        try {
            Mail::mailer($mailerName)->raw(
                "Hola,\n\n"
                ."Esta es una prueba de correo saliente de la plataforma ".config('app.name', 'CoreReports').".\n"
                ."Servidor SMTP: {$host}:{$port} (".strtoupper($enc).")\n"
                ."Remitente: {$fromName} <{$fromAddress}>\n\n"
                ."Desde este buzón se enviarán códigos de validación, notificaciones de pago, alertas de licencia y recuperación de contraseña.",
                function ($message) use ($destinatario, $fromAddress, $fromName): void {
                    $message->to($destinatario)
                        ->from($fromAddress, $fromName)
                        ->subject('Prueba de correo de plataforma — '.config('app.name', 'CoreReports'));
                }
            );

            return response()->json([
                'success' => true,
                'message' => "Conexión SMTP exitosa. Se envió un correo de prueba a {$destinatario}.",
                'destinatario' => $destinatario,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Error en prueba SMTP de plataforma', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo conectar o autenticar con el servidor SMTP proporcionado. Verifica Host, Puerto, Cifrado y credenciales.',
            ], 422);
        }
    }

    /**
     * Previene SSRF y escaneo de puertos internos en configuración/pruebas SMTP.
     */
    private function validarDestinoSmtpSeguro(string $host, int $port): ?string
    {
        $puertosPermitidos = [25, 465, 587, 2525];
        if (! in_array($port, $puertosPermitidos, true)) {
            return 'Puerto SMTP no permitido. Usa un puerto estándar (25, 465, 587 o 2525).';
        }

        $cleanHost = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($cleanHost === '' || preg_match('/[\s\/\\\\:@]/', $cleanHost)) {
            return 'El servidor SMTP (Host) no tiene un formato válido.';
        }

        if (
            $cleanHost === 'localhost'
            || str_ends_with($cleanHost, '.localhost')
            || str_ends_with($cleanHost, '.local')
            || str_ends_with($cleanHost, '.internal')
        ) {
            return 'El servidor SMTP no puede apuntar a direcciones locales o internas.';
        }

        $ipFlags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (filter_var($cleanHost, FILTER_VALIDATE_IP) !== false) {
            if (filter_var($cleanHost, FILTER_VALIDATE_IP, $ipFlags) === false) {
                return 'El servidor SMTP no puede apuntar a direcciones IP privadas o reservadas.';
            }

            return null;
        }

        if (! app()->runningUnitTests()) {
            $ips = @gethostbynamel($cleanHost) ?: [];
            if (function_exists('dns_get_record')) {
                $aaaa = @dns_get_record($cleanHost, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $rec) {
                        if (! empty($rec['ipv6'])) {
                            $ips[] = $rec['ipv6'];
                        }
                    }
                }
            }
            foreach (array_unique($ips) as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, $ipFlags) === false) {
                    return 'El servidor SMTP resuelve a una dirección IP interna o no permitida.';
                }
            }
        }

        return null;
    }

    /**
     * Garantiza que las 3 tablas del módulo de configuraciones existan ejecutando
     * la migración correspondiente de forma idempotente (útil en hosting SFTP-only).
     */
    private function asegurarTablas(): bool
    {
        $tablasConfigListas = Schema::hasTable('config_panel_usuarios')
            && Schema::hasTable('config_panel_tokens')
            && Schema::hasTable('configuracion_plataforma');

        if (! $tablasConfigListas) {
            try {
                Artisan::call('migrate', [
                    '--path' => 'database/migrations/2026_11_29_000002_create_config_panel_tables.php',
                    '--force' => true,
                ]);
            } catch (\Throwable $e) {
                Log::error('Error ejecutando migración automática de config-panel', [
                    'error' => $e->getMessage(),
                ]);

                return false;
            }
        }

        if (Schema::hasTable('migrations')) {
            $migracionesPendientes = [
                '2026_11_29_000003_update_role_limits_on_licencias' => 'database/migrations/2026_11_29_000003_update_role_limits_on_licencias.php',
                '2026_11_29_000004_sync_trial_dependencias_limit' => 'database/migrations/2026_11_29_000004_sync_trial_dependencias_limit.php',
                '2026_11_29_000005_normalize_manual_usuario_codes' => 'database/migrations/2026_11_29_000005_normalize_manual_usuario_codes.php',
                '2026_11_29_000006_add_categorias_and_auxiliar_role' => 'database/migrations/2026_11_29_000006_add_categorias_and_auxiliar_role.php',
                '2026_11_29_000007_create_ia_module_tables' => 'database/migrations/2026_11_29_000007_create_ia_module_tables.php',
            ];
            foreach ($migracionesPendientes as $nombre => $ruta) {
                try {
                    if (DB::table('migrations')->where('migration', $nombre)->doesntExist()) {
                        Artisan::call('migrate', [
                            '--path' => $ruta,
                            '--force' => true,
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::warning('No se pudo ejecutar migración ' . $nombre, ['error' => $e->getMessage()]);
                }
            }
        }

        return Schema::hasTable('config_panel_usuarios')
            && Schema::hasTable('config_panel_tokens')
            && Schema::hasTable('configuracion_plataforma');
    }

    private function existeUsuarioPermanente(): bool
    {
        return ConfigPanelUsuario::where('es_un_solo_uso', false)->exists();
    }

    /**
     * Crea el registro de acceso inicial de un solo uso únicamente si la tabla
     * está completamente vacía (nunca se ha creado ni consumido antes).
     */
    private function asegurarUsuarioInicial(): ?ConfigPanelUsuario
    {
        $existente = ConfigPanelUsuario::where('es_un_solo_uso', true)->first();
        if ($existente) {
            return $existente;
        }

        if (ConfigPanelUsuario::exists()) {
            return null;
        }

        $setupUser = trim((string) config('config_panel.setup_user', 'config_inicial'));
        $setupPass = (string) config('config_panel.setup_password', 'CoreSetup#2026!');

        if ($setupUser === '' || $setupPass === '') {
            return null;
        }

        return ConfigPanelUsuario::create([
            'usuario' => $setupUser,
            'nombre' => 'Acceso inicial (1 solo uso)',
            'password' => Hash::make($setupPass),
            'es_un_solo_uso' => true,
            'activo' => true,
        ]);
    }

    /**
     * @return array{0: string, 1: ConfigPanelToken}
     */
    private function emitirToken(ConfigPanelUsuario $usuario, string $tipo, int $ttlMinutes, Request $request): array
    {
        $plain = Str::random(64);

        $token = ConfigPanelToken::create([
            'config_panel_usuario_id' => $usuario->id,
            'token_hash' => hash('sha256', $plain),
            'tipo' => $tipo,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
            'expires_at' => now()->addMinutes($ttlMinutes),
            'last_used_at' => now(),
        ]);

        return [$plain, $token];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatearUsuario(ConfigPanelUsuario $usuario): array
    {
        return [
            'id' => $usuario->id,
            'usuario' => $usuario->usuario,
            'nombre' => $usuario->nombre,
            'ultimo_acceso' => $usuario->ultimo_acceso?->toIso8601String(),
            'created_at' => $usuario->created_at?->toIso8601String(),
        ];
    }
}

