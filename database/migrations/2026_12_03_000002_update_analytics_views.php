<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // MTTR sin COALESCE(..., NOW()) ni truncado a horas enteras.
        DB::statement("CREATE OR REPLACE VIEW vw_ticket_mttr AS
            SELECT t.id AS ticket_id, t.dependencia_id, t.equipo_id, t.fecha_solicitud, t.fecha_atencion,
                   TIMESTAMPDIFF(MINUTE, t.fecha_solicitud, t.fecha_atencion) / 60.0 AS horas_reparacion
            FROM tickets t
            WHERE t.deleted_at IS NULL
              AND t.estatus IN ('resuelto','cerrado')
              AND t.fecha_solicitud IS NOT NULL
              AND t.fecha_atencion IS NOT NULL
              AND t.fecha_atencion >= t.fecha_solicitud");

        // Horas-hombre reales por ejecutor único (excluye reportes descartados).
        DB::statement("CREATE OR REPLACE VIEW vw_horas_hombre AS
            SELECT r.id AS reporte_id, r.dependencia_id, r.fecha_inicio, r.fecha_fin,
                   TIMESTAMPDIFF(MINUTE, r.fecha_inicio, r.fecha_fin) * GREATEST(1, COALESCE(ej.num_ej, 1)) AS minutos
            FROM reportes r
            LEFT JOIN (
                SELECT reporte_id, COUNT(DISTINCT usuario_id) AS num_ej
                FROM reporte_ejecutores
                GROUP BY reporte_id
            ) ej ON ej.reporte_id = r.id
            WHERE r.deleted_at IS NULL
              AND r.estatus <> 'descartado'
              AND r.fecha_inicio IS NOT NULL
              AND r.fecha_fin IS NOT NULL
              AND r.fecha_fin > r.fecha_inicio");

        // Retrabajos: solo reportes de ticket o servicio, excluyendo descartados.
        DB::statement("CREATE OR REPLACE VIEW vw_reportes_retrabajo AS
            SELECT r.id AS reporte_id, r.dependencia_id, r.fecha_inicio, r.es_retrabajo, r.reporte_origen_id
            FROM reportes r
            WHERE r.deleted_at IS NULL
              AND r.tipo IN ('ticket','servicio')
              AND r.estatus <> 'descartado'");

        // Tiempos operativos en horas decimales (minutos / 60).
        DB::statement("CREATE OR REPLACE VIEW vw_tiempos_operativos AS
            SELECT r.id AS reporte_id, r.dependencia_id, r.fecha_inicio,
                   CASE WHEN r.hora_salida IS NOT NULL AND r.hora_llegada IS NOT NULL AND r.hora_llegada >= r.hora_salida
                        THEN TIMESTAMPDIFF(MINUTE, r.hora_salida, r.hora_llegada) / 60.0 ELSE NULL END AS t_atencion_horas,
                   CASE WHEN r.hora_llegada IS NOT NULL AND r.hora_inicio_trabajo IS NOT NULL AND r.hora_inicio_trabajo >= r.hora_llegada
                        THEN TIMESTAMPDIFF(MINUTE, r.hora_llegada, r.hora_inicio_trabajo) / 60.0 ELSE NULL END AS t_diagnostico_horas,
                   CASE WHEN r.hora_salida IS NOT NULL AND r.hora_regreso IS NOT NULL AND r.hora_regreso >= r.hora_salida
                        THEN TIMESTAMPDIFF(MINUTE, r.hora_salida, r.hora_regreso) / 60.0 ELSE NULL END AS t_utilizacion_horas
            FROM reportes r
            WHERE r.deleted_at IS NULL
              AND r.estatus <> 'descartado'");
    }

    public function down(): void
    {
        // Reversible manteniendo vistas activas
    }
};
