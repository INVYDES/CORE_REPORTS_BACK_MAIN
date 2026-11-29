<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Public Key de Mercado Pago: la usa el formulario de tarjeta (Card Payment
 * Brick) para que los datos de la tarjeta se capturen y tokenicen en
 * Mercado Pago sin pasar por el servidor de CsRecords. No es secreta.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('configuracion_pagos') || Schema::hasColumn('configuracion_pagos', 'public_key_produccion')) {
            return;
        }

        Schema::table('configuracion_pagos', function (Blueprint $table) {
            $table->string('public_key_produccion', 200)->nullable()->after('webhook_secret_produccion');
            $table->string('public_key_pruebas', 200)->nullable()->after('webhook_secret_pruebas');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('configuracion_pagos', 'public_key_produccion')) {
            Schema::table('configuracion_pagos', function (Blueprint $table) {
                $table->dropColumn(['public_key_produccion', 'public_key_pruebas']);
            });
        }
    }
};
