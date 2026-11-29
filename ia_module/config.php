<?php

declare(strict_types=1);

/**
 * Configuración privada del módulo desacoplado de IA (/ia_module/).
 * Lee variables del archivo .env del servidor (nunca se expone al frontend).
 */
if (! function_exists('ia_load_env_file')) {
    /**
     * @return array<string, string>
     */
    function ia_load_env_file(string $path): array
    {
        $vars = [];
        if (! is_file($path) || ! is_readable($path)) {
            return $vars;
        }

        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! is_array($lines)) {
            return $vars;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }
            [$key, $val] = explode('=', $trimmed, 2);
            $key = trim($key);
            $val = trim($val);
            if ($val !== '' && (
                (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))
            )) {
                $val = substr($val, 1, -1);
            }
            if ($key !== '') {
                $vars[$key] = $val;
            }
        }

        return $vars;
    }
}

if (! function_exists('ia_env')) {
    /**
     * @param  array<string, string>  $fileVars
     */
    function ia_env(string $key, array $fileVars, string $default = ''): string
    {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string) $val;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        if (isset($fileVars[$key]) && $fileVars[$key] !== '') {
            return (string) $fileVars[$key];
        }

        return $default;
    }
}

if (! function_exists('ia_get_config')) {
    /**
     * @return array{
     *   gemini_api_key: string,
     *   gemini_model: string,
     *   gemini_timeout_sec: int,
     *   cron_secret: string,
     *   db: array{host: string, port: string, database: string, username: string, password: string}
     * }
     */
    function ia_get_config(): array
    {
        static $cached = null;
        if (is_array($cached)) {
            return $cached;
        }

        $envCandidates = [
            dirname(__DIR__) . '/.env',
            dirname(__DIR__, 2) . '/core-reports-api/.env',
        ];
        $fileVars = [];
        foreach ($envCandidates as $candidate) {
            if (is_file($candidate)) {
                $fileVars = ia_load_env_file($candidate);
                break;
            }
        }

        $timeout = (int) ia_env('GEMINI_TIMEOUT_SEC', $fileVars, '15');
        if ($timeout < 5 || $timeout > 60) {
            $timeout = 15;
        }

        $cached = [
            'gemini_api_key' => ia_env('GEMINI_API_KEY', $fileVars, ''),
            'gemini_model' => ia_env('GEMINI_MODEL', $fileVars, 'gemini-2.5-flash'),
            'gemini_timeout_sec' => $timeout,
            'cron_secret' => ia_env('IA_CRON_SECRET', $fileVars, ''),
            'db' => [
                'host' => ia_env('DB_HOST', $fileVars, '127.0.0.1'),
                'port' => ia_env('DB_PORT', $fileVars, '3306'),
                'database' => ia_env('DB_DATABASE', $fileVars, ''),
                'username' => ia_env('DB_USERNAME', $fileVars, ''),
                'password' => ia_env('DB_PASSWORD', $fileVars, ''),
            ],
        ];

        return $cached;
    }
}

