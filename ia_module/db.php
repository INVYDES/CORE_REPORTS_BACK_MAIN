<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

if (! function_exists('ia_get_pdo')) {
    function ia_get_pdo(): PDO
    {
        static $pdo = null;
        if ($pdo instanceof PDO) {
            return $pdo;
        }

        $cfg = ia_get_config();
        $db = $cfg['db'];
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $db['host'],
            $db['port'],
            $db['database']
        );

        $pdo = new PDO($dsn, $db['username'], $db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);

        return $pdo;
    }
}

if (! function_exists('ia_ensure_schema')) {
    function ia_ensure_schema(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'ia_config_dependencia'");
            if ($stmt && $stmt->fetch()) {
                return;
            }
            $sqlPath = __DIR__ . '/schema.sql';
            if (! is_file($sqlPath)) {
                return;
            }
            $sql = (string) file_get_contents($sqlPath);
            $statements = array_filter(array_map('trim', explode(';', $sql)));
            foreach ($statements as $st) {
                if ($st === '' || str_starts_with($st, '--')) {
                    continue;
                }
                $pdo->exec($st);
            }
        } catch (Throwable) {
            // Silencioso: nunca interrumpir la operación principal
        }
    }
}

if (! function_exists('ia_get_dependencia_config')) {
    /**
     * @return array{
     *   dependencia_id: int,
     *   ia_activa: bool,
     *   max_tickets_saturado: int,
     *   dias_ventana_reincidencia: int,
     *   piloto_inicio: ?string,
     *   piloto_fin: ?string
     * }
     */
    function ia_get_dependencia_config(PDO $pdo, int $dependenciaId): array
    {
        $default = [
            'dependencia_id' => $dependenciaId,
            'ia_activa' => false,
            'max_tickets_saturado' => 5,
            'dias_ventana_reincidencia' => 25,
            'piloto_inicio' => null,
            'piloto_fin' => null,
        ];

        try {
            $stmt = $pdo->prepare(
                'SELECT ia_activa, max_tickets_saturado, dias_ventana_reincidencia, piloto_inicio, piloto_fin
                 FROM ia_config_dependencia
                 WHERE dependencia_id = :dep
                 LIMIT 1'
            );
            $stmt->execute([':dep' => $dependenciaId]);
            $row = $stmt->fetch();
            if (! is_array($row)) {
                return $default;
            }

            return [
                'dependencia_id' => $dependenciaId,
                'ia_activa' => ((int) $row['ia_activa']) === 1,
                'max_tickets_saturado' => max(1, (int) ($row['max_tickets_saturado'] ?: 5)),
                'dias_ventana_reincidencia' => max(1, (int) ($row['dias_ventana_reincidencia'] ?: 25)),
                'piloto_inicio' => $row['piloto_inicio'] ?? null,
                'piloto_fin' => $row['piloto_fin'] ?? null,
            ];
        } catch (Throwable) {
            return $default;
        }
    }
}

