<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Normaliza los códigos de acceso (`numero_empleado` -> "Usuario") ingresados
 * manualmente o con formatos legados (EMP-*, ADM-*, etc.) al esquema automático:
 *  - Coordinador (Admin) principal activo de cada cliente: `{dependencia_id}000` (ej. 11000)
 *  - Técnicos/usuarios subsecuentes del cliente: `{dependencia_id}001`, `{dependencia_id}002`, ...
 * Preserva los códigos que ya cumplen el esquema automático y evita colisiones globales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('usuarios') || ! Schema::hasColumn('usuarios', 'numero_empleado')) {
            return;
        }

        DB::transaction(function (): void {
            // Excluir usuarios de plataforma (Super Admin rol=4 o dependencias de plataforma)
            $plataformaDepIds = [];
            if (Schema::hasTable('dependencias') && Schema::hasColumn('dependencias', 'es_plataforma')) {
                $plataformaDepIds = DB::table('dependencias')
                    ->where('es_plataforma', true)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            // Mapa de códigos ocupados globalmente (lowercase => id de usuario)
            $ocupados = [];
            $todos = DB::table('usuarios')
                ->select(['id', 'dependencia_id', 'rol', 'numero_empleado', 'estado', 'deleted_at'])
                ->orderBy('id')
                ->get();

            foreach ($todos as $u) {
                $val = trim((string) ($u->numero_empleado ?? ''));
                if ($val !== '') {
                    $ocupados[mb_strtolower($val)] = (int) $u->id;
                }
            }

            // Agrupar usuarios de clientes reales por dependencia_id
            $porDep = [];
            foreach ($todos as $u) {
                $depId = (int) ($u->dependencia_id ?? 0);
                $rol = (int) ($u->rol ?? 0);
                if ($depId <= 0 || $rol === 4 || in_array($depId, $plataformaDepIds, true)) {
                    continue;
                }
                $porDep[$depId][] = $u;
            }

            $planCambios = [];

            foreach ($porDep as $depId => $lista) {
                $prefix = (string) $depId;
                $patternAdmin = '/^' . preg_quote($prefix, '/') . '000$/';
                $patternAny = '/^' . preg_quote($prefix, '/') . '(\d{3,})$/';

                // 1. Identificar al Coordinador (Admin) principal activo (rol 1 o 2, no archivado)
                $adminPrincipalId = null;
                $adminPrincipalRol = null;
                foreach ($lista as $u) {
                    $rol = (int) $u->rol;
                    if (($rol === 1 || $rol === 2) && $u->deleted_at === null) {
                        $actualCode = trim((string) ($u->numero_empleado ?? ''));
                        if (preg_match($patternAdmin, $actualCode) === 1) {
                            $adminPrincipalId = (int) $u->id;
                            $adminPrincipalRol = $rol;
                            break;
                        }
                        if ($adminPrincipalId === null || ($rol === 1 && $adminPrincipalRol !== 1)) {
                            $adminPrincipalId = (int) $u->id;
                            $adminPrincipalRol = $rol;
                        }
                    }
                }

                // Determinar qué usuarios necesitan normalización vs cuáles ya cumplen el esquema
                $pendientes = [];
                foreach ($lista as $u) {
                    $uid = (int) $u->id;
                    $actual = trim((string) ($u->numero_empleado ?? ''));
                    $esAdminPrincipal = ($uid === $adminPrincipalId);

                    if ($esAdminPrincipal) {
                        if (preg_match($patternAdmin, $actual) !== 1) {
                            $pendientes[] = $u;
                        }
                    } else {
                        if (! (preg_match($patternAny, $actual, $m) === 1 && (int) $m[1] >= 1)) {
                            $pendientes[] = $u;
                        }
                    }
                }

                if ($pendientes === []) {
                    continue;
                }

                // Liberar en el mapa global los códigos viejos de los usuarios que van a cambiar
                foreach ($pendientes as $u) {
                    $viejo = mb_strtolower(trim((string) ($u->numero_empleado ?? '')));
                    if ($viejo !== '' && ($ocupados[$viejo] ?? null) === (int) $u->id) {
                        unset($ocupados[$viejo]);
                    }
                }

                // Ordenar pendientes:
                // 1) Admin principal primero ({depId}000)
                // 2) Usuarios activos (deleted_at === null) por id ascendente ({depId}001, {depId}002...)
                // 3) Usuarios archivados (deleted_at !== null) por id ascendente (consecutivos siguientes)
                usort($pendientes, function ($a, $b) use ($adminPrincipalId): int {
                    $aAdmin = ((int) $a->id === $adminPrincipalId) ? 0 : 1;
                    $bAdmin = ((int) $b->id === $adminPrincipalId) ? 0 : 1;
                    if ($aAdmin !== $bAdmin) {
                        return $aAdmin <=> $bAdmin;
                    }
                    $aArch = $a->deleted_at === null ? 0 : 1;
                    $bArch = $b->deleted_at === null ? 0 : 1;
                    if ($aArch !== $bArch) {
                        return $aArch <=> $bArch;
                    }

                    return ((int) $a->id) <=> ((int) $b->id);
                });

                $seq = 1;
                foreach ($pendientes as $u) {
                    $uid = (int) $u->id;
                    $codigo = null;

                    if ($uid === $adminPrincipalId) {
                        $candidato = $prefix . '000';
                        if (! isset($ocupados[mb_strtolower($candidato)])) {
                            $codigo = $candidato;
                        }
                    }

                    if ($codigo === null) {
                        do {
                            $candidato = $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                            $seq++;
                        } while (isset($ocupados[mb_strtolower($candidato)]));
                        $codigo = $candidato;
                    }

                    $ocupados[mb_strtolower($codigo)] = $uid;
                    $planCambios[$uid] = $codigo;
                }
            }

            if ($planCambios === []) {
                return;
            }

            // Paso 1: marcadores temporales únicos para evitar colisiones intermedias de índice único
            foreach ($planCambios as $uid => $_nuevo) {
                DB::table('usuarios')
                    ->where('id', $uid)
                    ->update(['numero_empleado' => '__MIG_USR_' . $uid . '__']);
            }

            // Paso 2: escribir códigos definitivos
            foreach ($planCambios as $uid => $nuevo) {
                DB::table('usuarios')
                    ->where('id', $uid)
                    ->update(['numero_empleado' => $nuevo]);
            }
        });
    }

    public function down(): void
    {
        // No se revierten códigos de acceso ya normalizados.
    }
};
