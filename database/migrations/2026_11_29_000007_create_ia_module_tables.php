<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crea las tablas anexas e independientes del módulo opcional de IA (/ia_module/).
 * Desactivado por defecto (`ia_activa = 0`) por dependencia_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ia_config_dependencia')) {
            Schema::create('ia_config_dependencia', function (Blueprint $table): void {
                $table->unsignedBigInteger('dependencia_id')->primary();
                $table->boolean('ia_activa')->default(false)->index();
                $table->unsignedSmallInteger('max_tickets_saturado')->default(5);
                $table->unsignedSmallInteger('dias_ventana_reincidencia')->default(25);
                $table->date('piloto_inicio')->nullable();
                $table->date('piloto_fin')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ia_cola_eventos')) {
            Schema::create('ia_cola_eventos', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('dependencia_id');
                $table->enum('evento', ['ticket_creado', 'ticket_cerrado', 'servicio_creado', 'servicio_cerrado']);
                $table->unsignedBigInteger('ticket_id');
                $table->longText('payload_json');
                $table->enum('estado', ['pendiente', 'procesado', 'error'])->default('pendiente');
                $table->unsignedTinyInteger('intentos')->default(0);
                $table->text('ultimo_error')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->timestamp('processed_at')->nullable();

                $table->index(['estado', 'intentos', 'created_at'], 'idx_ia_cola_lote');
                $table->index(['dependencia_id', 'evento', 'ticket_id'], 'idx_ia_cola_dep');
            });
        }

        if (! Schema::hasTable('ia_tickets_analisis')) {
            Schema::create('ia_tickets_analisis', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticket_id');
                $table->enum('tipo_origen', ['ticket', 'servicio_programado'])->default('ticket');
                $table->unsignedBigInteger('dependencia_id');
                $table->string('categoria_ia', 120)->nullable();
                $table->string('especialidad_requerida', 120)->nullable();
                $table->string('sintoma_clave', 200)->nullable();
                $table->boolean('es_parche')->default(false);
                $table->text('motivo_parche_texto')->nullable();
                $table->boolean('parche_justificado')->default(false);
                $table->unsignedBigInteger('ticket_reincidencia_id')->nullable();
                $table->unsignedInteger('tiempo_resolucion_min')->nullable();
                $table->timestamps();

                $table->unique(['dependencia_id', 'tipo_origen', 'ticket_id'], 'uq_ia_analisis_dep_origen_id');
                $table->index(['dependencia_id', 'categoria_ia'], 'idx_ia_analisis_cat');
                $table->index(['dependencia_id', 'es_parche', 'parche_justificado'], 'idx_ia_analisis_parche');
                $table->index(['dependencia_id', 'ticket_reincidencia_id'], 'idx_ia_analisis_reinc');
            });
        }

        if (! Schema::hasTable('ia_resultados_texto')) {
            Schema::create('ia_resultados_texto', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('dependencia_id');
                $table->enum('tipo', ['recomendacion_ticket', 'auditoria_cierre', 'resumen_admin']);
                $table->unsignedBigInteger('referencia_id')->default(0);
                $table->text('texto_resultado');
                $table->timestamp('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->unique(['dependencia_id', 'tipo', 'referencia_id'], 'uq_ia_texto_dep_tipo_ref');
            });
        }
    }

    public function down(): void
    {
        // No se eliminan tablas IA para preservar trazabilidad histórica.
    }
};

