<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega:
 *  - `dependencias.categorias_servicio` (JSON): catálogo activo de especialidades por empresa
 *  - `usuarios.categoria_especialidad` (VARCHAR 100): especialidad asignada a Técnicos (3) y Auxiliares (5)
 *  - `tickets.categoria_especialidad`, `servicios.categoria_especialidad`, `reportes.categoria_especialidad`
 *    para registro interno y métricas por categoría
 *  - Rol 5 (`Auxiliar (Ayudante)`) en tabla `roles`
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dependencias') && ! Schema::hasColumn('dependencias', 'categorias_servicio')) {
            Schema::table('dependencias', function (Blueprint $table): void {
                $table->json('categorias_servicio')->nullable()->after('datos_facturacion');
            });
        }

        if (Schema::hasTable('usuarios') && ! Schema::hasColumn('usuarios', 'categoria_especialidad')) {
            Schema::table('usuarios', function (Blueprint $table): void {
                $table->string('categoria_especialidad', 100)->nullable()->after('rol');
                $table->index('categoria_especialidad');
            });
        }

        if (Schema::hasTable('tickets') && ! Schema::hasColumn('tickets', 'categoria_especialidad')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->string('categoria_especialidad', 100)->nullable()->after('usuario_asignado_id');
                $table->index('categoria_especialidad');
            });
        }

        if (Schema::hasTable('servicios') && ! Schema::hasColumn('servicios', 'categoria_especialidad')) {
            Schema::table('servicios', function (Blueprint $table): void {
                $table->string('categoria_especialidad', 100)->nullable()->after('usuario_asignado_id');
                $table->index('categoria_especialidad');
            });
        }

        if (Schema::hasTable('reportes') && ! Schema::hasColumn('reportes', 'categoria_especialidad')) {
            Schema::table('reportes', function (Blueprint $table): void {
                $table->string('categoria_especialidad', 100)->nullable()->after('categoria');
                $table->index('categoria_especialidad');
            });
        }

        if (Schema::hasTable('roles')) {
            $existe = DB::table('roles')->where('id', 5)->exists();
            if (! $existe) {
                DB::table('roles')->insert([
                    'id' => 5,
                    'nombre' => 'Auxiliar (Ayudante)',
                    'codigo' => 'auxiliar',
                    'descripcion' => 'Auxiliar operativo asignable con categoría de especialidad',
                    'es_base' => true,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Conserva columnas y catálogo para evitar pérdida de datos históricos.
    }
};

