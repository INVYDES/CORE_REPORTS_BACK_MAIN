<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PayPal como segunda pasarela. Comparte el ambiente activo (producción o
 * pruebas/sandbox) con Mercado Pago; las credenciales se guardan cifradas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('configuracion_pagos') || Schema::hasColumn('configuracion_pagos', 'paypal_habilitado')) {
            return;
        }

        Schema::table('configuracion_pagos', function (Blueprint $table) {
            $table->boolean('paypal_habilitado')->default(false)->after('cuenta_pruebas');
            $table->string('paypal_client_id_produccion', 200)->nullable()->after('paypal_habilitado');
            $table->text('paypal_secret_produccion')->nullable()->after('paypal_client_id_produccion');
            $table->json('paypal_cuenta_produccion')->nullable()->after('paypal_secret_produccion');
            $table->string('paypal_client_id_pruebas', 200)->nullable()->after('paypal_cuenta_produccion');
            $table->text('paypal_secret_pruebas')->nullable()->after('paypal_client_id_pruebas');
            $table->json('paypal_cuenta_pruebas')->nullable()->after('paypal_secret_pruebas');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('configuracion_pagos', 'paypal_habilitado')) {
            Schema::table('configuracion_pagos', function (Blueprint $table) {
                $table->dropColumn([
                    'paypal_habilitado',
                    'paypal_client_id_produccion', 'paypal_secret_produccion', 'paypal_cuenta_produccion',
                    'paypal_client_id_pruebas', 'paypal_secret_pruebas', 'paypal_cuenta_pruebas',
                ]);
            });
        }
    }
};
