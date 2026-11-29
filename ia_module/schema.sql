-- ============================================================================
-- cReport - Módulo Opcional y Desacoplado de Inteligencia Operativa con IA
-- Multi-tenant por dependencia_id | Tablas anexas independientes del core
-- ============================================================================

CREATE TABLE IF NOT EXISTS `ia_config_dependencia` (
    `dependencia_id` BIGINT UNSIGNED NOT NULL,
    `ia_activa` TINYINT(1) NOT NULL DEFAULT 0,
    `max_tickets_saturado` SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    `dias_ventana_reincidencia` SMALLINT UNSIGNED NOT NULL DEFAULT 25,
    `piloto_inicio` DATE NULL DEFAULT NULL,
    `piloto_fin` DATE NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`dependencia_id`),
    KEY `idx_ia_cfg_activa` (`ia_activa`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ia_cola_eventos` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `dependencia_id` BIGINT UNSIGNED NOT NULL,
    `evento` ENUM('ticket_creado', 'ticket_cerrado', 'servicio_creado', 'servicio_cerrado') NOT NULL,
    `ticket_id` BIGINT UNSIGNED NOT NULL,
    `payload_json` LONGTEXT NOT NULL,
    `estado` ENUM('pendiente', 'procesado', 'error') NOT NULL DEFAULT 'pendiente',
    `intentos` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `ultimo_error` TEXT NULL DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `processed_at` TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ia_cola_lote` (`estado`, `intentos`, `created_at`),
    KEY `idx_ia_cola_dep` (`dependencia_id`, `evento`, `ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ia_tickets_analisis` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `ticket_id` BIGINT UNSIGNED NOT NULL,
    `tipo_origen` ENUM('ticket', 'servicio_programado') NOT NULL DEFAULT 'ticket',
    `dependencia_id` BIGINT UNSIGNED NOT NULL,
    `categoria_ia` VARCHAR(120) NULL DEFAULT NULL,
    `especialidad_requerida` VARCHAR(120) NULL DEFAULT NULL,
    `sintoma_clave` VARCHAR(200) NULL DEFAULT NULL,
    `es_parche` TINYINT(1) NOT NULL DEFAULT 0,
    `motivo_parche_texto` TEXT NULL DEFAULT NULL,
    `parche_justificado` TINYINT(1) NOT NULL DEFAULT 0,
    `ticket_reincidencia_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `tiempo_resolucion_min` INT UNSIGNED NULL DEFAULT NULL,
    `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ia_analisis_dep_origen_id` (`dependencia_id`, `tipo_origen`, `ticket_id`),
    KEY `idx_ia_analisis_cat` (`dependencia_id`, `categoria_ia`),
    KEY `idx_ia_analisis_parche` (`dependencia_id`, `es_parche`, `parche_justificado`),
    KEY `idx_ia_analisis_reinc` (`dependencia_id`, `ticket_reincidencia_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ia_resultados_texto` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `dependencia_id` BIGINT UNSIGNED NOT NULL,
    `tipo` ENUM('recomendacion_ticket', 'auditoria_cierre', 'resumen_admin') NOT NULL,
    `referencia_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `texto_resultado` TEXT NOT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_ia_texto_dep_tipo_ref` (`dependencia_id`, `tipo`, `referencia_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

