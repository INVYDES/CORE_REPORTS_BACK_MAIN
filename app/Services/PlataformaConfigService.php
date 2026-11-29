<?php

namespace App\Services;

use App\Models\ConfiguracionPlataforma;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class PlataformaConfigService
{
    public const CACHE_KEY = 'plataforma_configuracion_runtime_v1';

    public const TIPOS_CORREO_VALIDOS = [
        'verificacion',
        'recuperacion',
        'pago',
        'licencia',
        'bienvenida',
        'notificacion',
    ];

    private const CLAVES_CIFRADAS = [
        'mercadopago_access_token',
        'mercadopago_webhook_secret',
        'mail_password',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $baseline = null;

    /**
     * Captura los valores originales de config() (respaldados por .env) antes
     * de aplicar sobrescrituras desde base de datos. Funciona incluso con config:cache.
     *
     * @return array<string, mixed>
     */
    private function baseline(): array
    {
        if (self::$baseline === null) {
            self::$baseline = [
                'mp_token' => (string) (config('services.mercadopago.token') ?? ''),
                'mp_public_key' => (string) (config('services.mercadopago.public_key') ?? ''),
                'mp_webhook_secret' => (string) (config('services.mercadopago.webhook_secret') ?? ''),
                'mp_modo' => (string) (config('services.mercadopago.modo') ?? 'produccion'),
                'mp_use_bricks' => (bool) config('services.mercadopago.use_checkout_bricks', false),
                'mail_default' => (string) (config('mail.default') ?? 'log'),
                'mail_host' => (string) (config('mail.mailers.smtp.host') ?? ''),
                'mail_port' => (int) (config('mail.mailers.smtp.port') ?: 587),
                'mail_scheme' => (string) (config('mail.mailers.smtp.scheme') ?? ''),
                'mail_username' => (string) (config('mail.mailers.smtp.username') ?? ''),
                'mail_password' => (string) (config('mail.mailers.smtp.password') ?? ''),
                'mail_from_address' => (string) (config('mail.from.address') ?? ''),
                'mail_from_name' => (string) (config('mail.from.name') ?? config('app.name', 'CoreReports')),
            ];
        }

        return self::$baseline;
    }

    /**
     * Aplica las configuraciones guardadas en base de datos sobre config()
     * en tiempo de ejecución. Si una sección no está activada en BD, se
     * conserva la configuración de respaldo proveniente de .env.
     */
    public function aplicarEnRuntime(): void
    {
        $this->baseline();

        try {
            $datos = $this->cargarMapa();
        } catch (\Throwable) {
            return;
        }

        if ($datos === []) {
            return;
        }

        // 1. Mercado Pago
        if (array_key_exists('mercadopago_use_checkout_bricks', $datos)) {
            config([
                'services.mercadopago.use_checkout_bricks' => $this->toBool($datos['mercadopago_use_checkout_bricks']),
            ]);
        }

        if ($this->toBool($datos['mercadopago_activo'] ?? false)) {
            $mpConfig = [];
            if (! empty($datos['mercadopago_access_token'])) {
                $mpConfig['services.mercadopago.token'] = $datos['mercadopago_access_token'];
            }
            if (! empty($datos['mercadopago_public_key'])) {
                $mpConfig['services.mercadopago.public_key'] = $datos['mercadopago_public_key'];
            }
            if (! empty($datos['mercadopago_webhook_secret'])) {
                $mpConfig['services.mercadopago.webhook_secret'] = $datos['mercadopago_webhook_secret'];
            }
            if (! empty($datos['mercadopago_modo'])) {
                $mpConfig['services.mercadopago.modo'] = $datos['mercadopago_modo'];
            }
            if ($mpConfig !== []) {
                config($mpConfig);
            }
        }

        // 2. Correo SMTP de la plataforma
        if ($this->toBool($datos['mail_activo'] ?? false) && ! empty($datos['mail_host'])) {
            $enc = strtolower(trim((string) ($datos['mail_encryption'] ?? 'tls')));
            $scheme = $enc === 'ssl' ? 'smtps' : 'smtp';
            $port = (int) ($datos['mail_port'] ?: ($enc === 'ssl' ? 465 : 587));

            $mailConfig = [
                'mail.default' => 'smtp',
                'mail.mailers.smtp.transport' => 'smtp',
                'mail.mailers.smtp.scheme' => $scheme,
                'mail.mailers.smtp.host' => trim((string) $datos['mail_host']),
                'mail.mailers.smtp.port' => $port,
                'mail.mailers.smtp.encryption' => in_array($enc, ['tls', 'ssl'], true) ? $enc : null,
                'mail.mailers.smtp.username' => trim((string) ($datos['mail_username'] ?? '')),
            ];

            if (! empty($datos['mail_password'])) {
                $mailConfig['mail.mailers.smtp.password'] = $datos['mail_password'];
            }
            if (! empty($datos['mail_from_address'])) {
                $mailConfig['mail.from.address'] = trim((string) $datos['mail_from_address']);
            }
            if (! empty($datos['mail_from_name'])) {
                $mailConfig['mail.from.name'] = trim((string) $datos['mail_from_name']);
            }

            config($mailConfig);

            try {
                Mail::purge('smtp');
            } catch (\Throwable) {
                // Ignorar si MailManager aún no fue resuelto
            }
        }

        // 3. Reglas de correo automatizado de la plataforma
        $correoRules = [];
        if (array_key_exists('correo_verificacion_obligatoria', $datos)) {
            $correoRules['correo.verificacion_obligatoria'] = $this->toBool($datos['correo_verificacion_obligatoria']);
        }
        if (array_key_exists('correo_tipos_habilitados', $datos)) {
            $tipos = $this->parsearTipos($datos['correo_tipos_habilitados']);
            $correoRules['correo.tipos_habilitados'] = $tipos;
        }
        if (! empty($datos['correo_codigo_expiracion_minutos'])) {
            $correoRules['correo.codigo_expiracion_minutos'] = max(5, (int) $datos['correo_codigo_expiracion_minutos']);
        }
        if (! empty($datos['correo_reenvio_segundos'])) {
            $correoRules['correo.reenvio_segundos'] = max(10, (int) $datos['correo_reenvio_segundos']);
        }
        if (! empty($datos['correo_max_intentos_codigo'])) {
            $correoRules['correo.max_intentos_codigo'] = max(1, (int) $datos['correo_max_intentos_codigo']);
        }
        if ($correoRules !== []) {
            config($correoRules);
        }
    }

    /**
     * Devuelve el estado completo para el panel de configuraciones (sin exponer secretos planos).
     *
     * @return array<string, mixed>
     */
    public function obtenerParaPanel(): array
    {
        $base = $this->baseline();
        $datos = $this->cargarMapa();

        $mpActivoDb = $this->toBool($datos['mercadopago_activo'] ?? false);
        $mpTokenDb = (string) ($datos['mercadopago_access_token'] ?? '');
        $mpSecretDb = (string) ($datos['mercadopago_webhook_secret'] ?? '');
        $mpPublicDb = (string) ($datos['mercadopago_public_key'] ?? '');
        $mpModoDb = (string) ($datos['mercadopago_modo'] ?? '');

        $mpTokenEnv = (string) $base['mp_token'];
        $mpPublicEnv = (string) $base['mp_public_key'];
        $mpSecretEnv = (string) $base['mp_webhook_secret'];

        $mpOrigen = 'sin_configurar';
        if ($mpActivoDb && $mpTokenDb !== '') {
            $mpOrigen = 'db';
        } elseif ($mpTokenEnv !== '') {
            $mpOrigen = 'env';
        }

        $mailActivoDb = $this->toBool($datos['mail_activo'] ?? false);
        $mailHostDb = (string) ($datos['mail_host'] ?? '');
        $mailPassDb = (string) ($datos['mail_password'] ?? '');

        $mailMailerEnv = (string) $base['mail_default'];
        $mailHostEnv = (string) $base['mail_host'];
        $mailPassEnv = (string) $base['mail_password'];

        $mailOrigen = 'sin_configurar';
        if ($mailActivoDb && $mailHostDb !== '') {
            $mailOrigen = 'db';
        } elseif ($mailMailerEnv === 'smtp' && $mailHostEnv !== '') {
            $mailOrigen = 'env';
        }

        $tiposActivos = array_key_exists('correo_tipos_habilitados', $datos)
            ? $this->parsearTipos($datos['correo_tipos_habilitados'])
            : (array) config('correo.tipos_habilitados', ['verificacion', 'recuperacion', 'licencia', 'pago']);

        $verifOblig = array_key_exists('correo_verificacion_obligatoria', $datos)
            ? $this->toBool($datos['correo_verificacion_obligatoria'])
            : (bool) config('correo.verificacion_obligatoria', true);

        $mpUseBricks = array_key_exists('mercadopago_use_checkout_bricks', $datos)
            ? $this->toBool($datos['mercadopago_use_checkout_bricks'])
            : (bool) $base['mp_use_bricks'];

        return [
            'pagos' => [
                'mercadopago_activo' => $mpActivoDb,
                'use_checkout_bricks' => $mpUseBricks,
                'mercadopago_modo' => $mpModoDb !== '' ? $mpModoDb : (string) $base['mp_modo'],
                'mercadopago_public_key' => $mpPublicDb !== '' ? $mpPublicDb : $mpPublicEnv,
                'has_access_token' => $mpTokenDb !== '',
                'access_token_preview' => $mpTokenDb !== '' ? $this->enmascarar($mpTokenDb) : '',
                'has_webhook_secret' => $mpSecretDb !== '',
                'webhook_secret_preview' => $mpSecretDb !== '' ? $this->enmascarar($mpSecretDb) : '',
                'env_has_access_token' => $mpTokenEnv !== '',
                'env_has_webhook_secret' => $mpSecretEnv !== '',
                'origen_activo' => $mpOrigen,
                'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/mercadopago/licencia-webhook',
            ],
            'correo' => [
                'mail_activo' => $mailActivoDb,
                'mail_host' => $mailHostDb !== '' ? $mailHostDb : $mailHostEnv,
                'mail_port' => (int) (($datos['mail_port'] ?? '') !== '' ? $datos['mail_port'] : $base['mail_port']),
                'mail_encryption' => ($datos['mail_encryption'] ?? '') !== ''
                    ? (string) $datos['mail_encryption']
                    : $this->encryptionDesdeBase($base),
                'mail_username' => ($datos['mail_username'] ?? '') !== ''
                    ? (string) $datos['mail_username']
                    : (string) $base['mail_username'],
                'mail_from_address' => ($datos['mail_from_address'] ?? '') !== ''
                    ? (string) $datos['mail_from_address']
                    : (string) $base['mail_from_address'],
                'mail_from_name' => ($datos['mail_from_name'] ?? '') !== ''
                    ? (string) $datos['mail_from_name']
                    : (string) $base['mail_from_name'],
                'has_mail_password' => $mailPassDb !== '',
                'env_has_mail_password' => $mailPassEnv !== '',
                'origen_activo' => $mailOrigen,
                'correo_verificacion_obligatoria' => $verifOblig,
                'correo_tipos_habilitados' => $tiposActivos,
                'correo_codigo_expiracion_minutos' => (int) (($datos['correo_codigo_expiracion_minutos'] ?? '') !== ''
                    ? $datos['correo_codigo_expiracion_minutos']
                    : config('correo.codigo_expiracion_minutos', 20)),
                'correo_reenvio_segundos' => (int) (($datos['correo_reenvio_segundos'] ?? '') !== ''
                    ? $datos['correo_reenvio_segundos']
                    : config('correo.reenvio_segundos', 60)),
                'correo_max_intentos_codigo' => (int) (($datos['correo_max_intentos_codigo'] ?? '') !== ''
                    ? $datos['correo_max_intentos_codigo']
                    : config('correo.max_intentos_codigo', 5)),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function guardarPagos(array $data, string $actor): void
    {
        $this->guardarClave('mercadopago_activo', 'pagos', ! empty($data['mercadopago_activo']) ? '1' : '0', false, $actor);
        if (array_key_exists('use_checkout_bricks', $data)) {
            $this->guardarClave(
                'mercadopago_use_checkout_bricks',
                'pagos',
                ! empty($data['use_checkout_bricks']) ? '1' : '0',
                false,
                $actor
            );
        }
        $this->guardarClave('mercadopago_modo', 'pagos', (string) ($data['mercadopago_modo'] ?? 'produccion'), false, $actor);
        $this->guardarClave('mercadopago_public_key', 'pagos', trim((string) ($data['mercadopago_public_key'] ?? '')), false, $actor);

        if (! empty($data['limpiar_access_token'])) {
            $this->guardarClave('mercadopago_access_token', 'pagos', '', true, $actor);
        } elseif (isset($data['mercadopago_access_token']) && trim((string) $data['mercadopago_access_token']) !== '') {
            $this->guardarClave('mercadopago_access_token', 'pagos', trim((string) $data['mercadopago_access_token']), true, $actor);
        }

        if (! empty($data['limpiar_webhook_secret'])) {
            $this->guardarClave('mercadopago_webhook_secret', 'pagos', '', true, $actor);
        } elseif (isset($data['mercadopago_webhook_secret']) && trim((string) $data['mercadopago_webhook_secret']) !== '') {
            $this->guardarClave('mercadopago_webhook_secret', 'pagos', trim((string) $data['mercadopago_webhook_secret']), true, $actor);
        }

        $this->limpiarCache();
        $this->aplicarEnRuntime();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function guardarCorreo(array $data, string $actor): void
    {
        $this->guardarClave('mail_activo', 'correo', ! empty($data['mail_activo']) ? '1' : '0', false, $actor);
        $this->guardarClave('mail_host', 'correo', trim((string) ($data['mail_host'] ?? '')), false, $actor);
        $this->guardarClave('mail_port', 'correo', (string) (int) ($data['mail_port'] ?? 587), false, $actor);
        $this->guardarClave('mail_encryption', 'correo', strtolower(trim((string) ($data['mail_encryption'] ?? 'tls'))), false, $actor);
        $this->guardarClave('mail_username', 'correo', trim((string) ($data['mail_username'] ?? '')), false, $actor);
        $this->guardarClave('mail_from_address', 'correo', trim((string) ($data['mail_from_address'] ?? '')), false, $actor);
        $this->guardarClave('mail_from_name', 'correo', trim((string) ($data['mail_from_name'] ?? '')), false, $actor);

        if (! empty($data['limpiar_mail_password'])) {
            $this->guardarClave('mail_password', 'correo', '', true, $actor);
        } elseif (isset($data['mail_password']) && trim((string) $data['mail_password']) !== '') {
            $this->guardarClave('mail_password', 'correo', trim((string) $data['mail_password']), true, $actor);
        }

        if (array_key_exists('correo_verificacion_obligatoria', $data)) {
            $this->guardarClave(
                'correo_verificacion_obligatoria',
                'correo',
                ! empty($data['correo_verificacion_obligatoria']) ? '1' : '0',
                false,
                $actor
            );
        }

        if (array_key_exists('correo_tipos_habilitados', $data) && is_array($data['correo_tipos_habilitados'])) {
            $limpios = array_values(array_intersect(
                array_map(fn ($v) => strtolower(trim((string) $v)), $data['correo_tipos_habilitados']),
                self::TIPOS_CORREO_VALIDOS
            ));
            $this->guardarClave('correo_tipos_habilitados', 'correo', json_encode($limpios) ?: '[]', false, $actor);
        }

        if (isset($data['correo_codigo_expiracion_minutos'])) {
            $this->guardarClave('correo_codigo_expiracion_minutos', 'correo', (string) max(5, (int) $data['correo_codigo_expiracion_minutos']), false, $actor);
        }
        if (isset($data['correo_reenvio_segundos'])) {
            $this->guardarClave('correo_reenvio_segundos', 'correo', (string) max(10, (int) $data['correo_reenvio_segundos']), false, $actor);
        }
        if (isset($data['correo_max_intentos_codigo'])) {
            $this->guardarClave('correo_max_intentos_codigo', 'correo', (string) max(1, (int) $data['correo_max_intentos_codigo']), false, $actor);
        }

        $this->limpiarCache();
        $this->aplicarEnRuntime();
    }

    public function obtenerValorDescifrado(string $clave, ?string $default = null): ?string
    {
        $datos = $this->cargarMapa();

        if (! array_key_exists($clave, $datos) || $datos[$clave] === null || $datos[$clave] === '') {
            return $default;
        }

        return (string) $datos[$clave];
    }

    public function limpiarCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // Ignorar si el store de caché no está disponible
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function cargarMapa(): array
    {
        if (! Schema::hasTable('configuracion_plataforma')) {
            return [];
        }

        $filas = Cache::remember(self::CACHE_KEY, 60, function (): array {
            return ConfiguracionPlataforma::query()
                ->get(['clave', 'valor', 'cifrado'])
                ->map(fn (ConfiguracionPlataforma $row) => [
                    'clave' => $row->clave,
                    'valor' => $row->valor,
                    'cifrado' => (bool) $row->cifrado,
                ])
                ->all();
        });

        $mapa = [];
        foreach ($filas as $fila) {
            $clave = (string) $fila['clave'];
            $valor = $fila['valor'];
            if ($valor !== null && $valor !== '' && ($fila['cifrado'] || in_array($clave, self::CLAVES_CIFRADAS, true))) {
                try {
                    $valor = Crypt::decryptString((string) $valor);
                } catch (\Throwable) {
                    $valor = (string) $valor;
                }
            }
            $mapa[$clave] = $valor;
        }

        return $mapa;
    }

    private function guardarClave(string $clave, string $grupo, string $valor, bool $cifrar, string $actor): void
    {
        $valorFinal = ($cifrar && $valor !== '') ? Crypt::encryptString($valor) : $valor;

        ConfiguracionPlataforma::updateOrCreate(
            ['clave' => $clave],
            [
                'grupo' => $grupo,
                'valor' => $valorFinal,
                'cifrado' => $cifrar,
                'actualizado_por' => mb_substr($actor, 0, 120),
            ]
        );
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return list<string>
     */
    private function parsearTipos(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('strval', $raw)));
        }

        $str = trim((string) $raw);
        if ($str === '') {
            return [];
        }

        if (str_starts_with($str, '[')) {
            $decoded = json_decode($str, true);
            if (is_array($decoded)) {
                return array_values(array_filter(array_map('strval', $decoded)));
            }
        }

        return array_values(array_filter(array_map('trim', explode(',', $str))));
    }

    /**
     * @param  array<string, mixed>  $base
     */
    private function encryptionDesdeBase(array $base): string
    {
        $scheme = strtolower(trim((string) ($base['mail_scheme'] ?? '')));
        if ($scheme === 'smtps' || $scheme === 'ssl') {
            return 'ssl';
        }
        $port = (int) ($base['mail_port'] ?? 587);

        return $port === 465 ? 'ssl' : 'tls';
    }

    private function enmascarar(string $secreto): string
    {
        $len = strlen($secreto);
        if ($len <= 8) {
            return str_repeat('•', max(6, $len));
        }
        $prefix = substr($secreto, 0, min(8, $len - 4));
        $suffix = substr($secreto, -4);

        return $prefix.'••••••'.$suffix;
    }
}
