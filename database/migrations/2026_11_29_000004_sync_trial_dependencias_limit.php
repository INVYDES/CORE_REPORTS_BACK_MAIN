<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sincroniza el límite de técnicos y administradores de las dependencias existentes
 * en plan Libre/Gratis (`tipo_licencia = 'trial'`) para reflejar:
 *  - 1 Coordinador (Admin) + 2 técnicos (el admin no cuenta contra `limite_usuarios`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dependencias')) {
            $update = ['limite_usuarios' => 2];
            if (Schema::hasColumn('dependencias', 'limite_admins')) {
                $update['limite_admins'] = 1;
            }

            $query = DB::table('dependencias')->where('tipo_licencia', 'trial');
            if (Schema::hasColumn('dependencias', 'es_plataforma')) {
                $query->where('es_plataforma', false);
            }
            $query->update($update);
        }

        if (Schema::hasTable('suscripciones')) {
            DB::table('suscripciones')
                ->whereIn('plan', ['trial', 'gratis'])
                ->update(['limite_usuarios' => 2]);
        }
    }

    public function down(): void
    {
        // No se revierten límites de dependencias existentes.
    }
};

