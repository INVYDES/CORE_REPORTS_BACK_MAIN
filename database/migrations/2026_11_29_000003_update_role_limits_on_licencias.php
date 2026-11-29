<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ajusta el reparto de roles por licencia:
 *  - Libre: 1 admin + 2 técnicos
 *  - 5 usuarios: 1 admin + 5 técnicos
 *  - 10 usuarios: 1 admin + 10 técnicos
 *  - 30 usuarios: 1 admin + 30 técnicos
 * El administrador no cuenta contra el límite de técnicos (limite_usuarios / max_usuarios).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('licencias')) {
            $planes = [
                'trial' => [1, 2, 'Sin costo de por vida · 1 admin + 2 técnicos'],
                'usuarios_5_mensual' => [1, 5, '1 admin + hasta 5 técnicos · $849 MXN al mes · incluye 1 mes gratis'],
                'usuarios_5_anual' => [1, 5, '1 admin + hasta 5 técnicos · $9,339 MXN al año · incluye 1 mes gratis'],
                'usuarios_10_mensual' => [1, 10, '1 admin + hasta 10 técnicos · $1,499 MXN al mes · incluye 1 mes gratis'],
                'usuarios_10_anual' => [1, 10, '1 admin + hasta 10 técnicos · $16,489 MXN al año · incluye 1 mes gratis'],
                'usuarios_30_mensual' => [1, 30, '1 admin + hasta 30 técnicos · $4,050 MXN al mes · incluye 1 mes gratis'],
                'usuarios_30_anual' => [1, 30, '1 admin + hasta 30 técnicos · $44,550 MXN al año · incluye 1 mes gratis'],
            ];

            $tieneMaxAdmins = Schema::hasColumn('licencias', 'max_admins');
            foreach ($planes as $codigo => [$admins, $tecnicos, $descripcion]) {
                $update = [
                    'max_usuarios' => $tecnicos,
                    'descripcion' => $descripcion,
                ];
                if ($tieneMaxAdmins) {
                    $update['max_admins'] = $admins;
                }
                DB::table('licencias')->where('codigo', $codigo)->update($update);
            }
        }

        if (Schema::hasTable('dependencias') && Schema::hasColumn('dependencias', 'limite_admins')) {
            DB::table('dependencias')
                ->where('es_plataforma', false)
                ->where('limite_usuarios', '<=', 30)
                ->update(['limite_admins' => 1]);
        }
    }

    public function down(): void
    {
        // No se revierten datos de licencias existentes para evitar inconsistencias.
    }
};

