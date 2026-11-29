<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reparto de usuarios por plan: cuántos pueden ser administradores; el resto
 * son técnicos.
 *   Gratis      2 usuarios = 1 admin + 1 técnico
 *   5 usuarios  = 1 admin + 4 técnicos
 *   10 usuarios = 2 admins + 8 técnicos
 *   30 usuarios = 5 admins + 25 técnicos
 */
return new class extends Migration
{
    /** @var array<string, array{0: int, 1: string}> codigo => [max_admins, descripcion] */
    private array $planes = [
        'trial' => [1, 'Sin costo de por vida · 2 usuarios (1 admin + 1 técnico)'],
        'usuarios_5_mensual' => [1, 'Hasta 5 usuarios (1 admin + 4 técnicos) · $399 MXN al mes · incluye 1 mes gratis'],
        'usuarios_5_anual' => [1, 'Hasta 5 usuarios (1 admin + 4 técnicos) · $3,990 MXN al año · incluye 1 mes gratis'],
        'usuarios_10_mensual' => [2, 'Hasta 10 usuarios (2 admins + 8 técnicos) · $699 MXN al mes · incluye 1 mes gratis'],
        'usuarios_10_anual' => [2, 'Hasta 10 usuarios (2 admins + 8 técnicos) · $6,990 MXN al año · incluye 1 mes gratis'],
        'usuarios_30_mensual' => [5, 'Hasta 30 usuarios (5 admins + 25 técnicos) · $1,999 MXN al mes · incluye 1 mes gratis'],
        'usuarios_30_anual' => [5, 'Hasta 30 usuarios (5 admins + 25 técnicos) · $19,990 MXN al año · incluye 1 mes gratis'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('licencias') && ! Schema::hasColumn('licencias', 'max_admins')) {
            Schema::table('licencias', function (Blueprint $table) {
                $table->unsignedSmallInteger('max_admins')->nullable()->after('max_usuarios');
            });
        }

        if (Schema::hasTable('dependencias') && ! Schema::hasColumn('dependencias', 'limite_admins')) {
            Schema::table('dependencias', function (Blueprint $table) {
                $table->unsignedSmallInteger('limite_admins')->nullable()->after('limite_usuarios');
            });
        }

        if (Schema::hasTable('licencias')) {
            foreach ($this->planes as $codigo => [$admins, $descripcion]) {
                DB::table('licencias')->where('codigo', $codigo)->update([
                    'max_admins' => $admins,
                    'descripcion' => $descripcion,
                ]);
            }
        }

        // Empresas existentes: el límite se deriva de su límite de usuarios.
        // No se quitan administradores que ya tengan; solo se impide crear más.
        if (Schema::hasTable('dependencias')) {
            DB::table('dependencias')->whereNull('limite_admins')->where('limite_usuarios', '<=', 5)->update(['limite_admins' => 1]);
            DB::table('dependencias')->whereNull('limite_admins')->where('limite_usuarios', '<=', 10)->update(['limite_admins' => 2]);
            DB::table('dependencias')->whereNull('limite_admins')->where('limite_usuarios', '<=', 30)->update(['limite_admins' => 5]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('dependencias', 'limite_admins')) {
            Schema::table('dependencias', fn (Blueprint $table) => $table->dropColumn('limite_admins'));
        }
        if (Schema::hasColumn('licencias', 'max_admins')) {
            Schema::table('licencias', fn (Blueprint $table) => $table->dropColumn('max_admins'));
        }
    }
};
