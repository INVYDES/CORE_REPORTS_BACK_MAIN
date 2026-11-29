<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración de cobro de la plataforma (una sola fila), editable desde el
 * panel del SuperAdmin. Define a qué cuenta de Mercado Pago entra el dinero
 * de las licencias. Los tokens y secretos se guardan cifrados (APP_KEY).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('configuracion_pagos')) {
            return;
        }

        Schema::create('configuracion_pagos', function (Blueprint $table) {
            $table->id();
            $table->string('ambiente', 20)->default('produccion'); // produccion | pruebas
            $table->boolean('pagos_habilitados')->default(true);

            $table->text('access_token_produccion')->nullable();
            $table->text('webhook_secret_produccion')->nullable();
            $table->string('collector_id_produccion', 40)->nullable();
            $table->json('cuenta_produccion')->nullable();

            $table->text('access_token_pruebas')->nullable();
            $table->text('webhook_secret_pruebas')->nullable();
            $table->string('collector_id_pruebas', 40)->nullable();
            $table->json('cuenta_pruebas')->nullable();

            $table->foreignId('actualizado_por')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuracion_pagos');
    }
};
