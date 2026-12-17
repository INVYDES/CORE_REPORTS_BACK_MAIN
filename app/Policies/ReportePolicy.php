<?php

namespace App\Policies;

use App\Enums\RolUsuario;
use App\Models\Reporte;
use App\Models\Usuario;

class ReportePolicy
{
    public function viewAny(Usuario $user): bool
    {
        return true;
    }

    public function view(Usuario $user, Reporte $reporte): bool
    {
        return $reporte->dependencia_id === $user->dependencia_id;
    }

    public function create(Usuario $user): bool
    {
        // Personal operativo de campo: Supervisor (2), Técnico (3), Auxiliar (5) e Ingeniero de Soporte (6).
        return in_array((int) $user->rol, [
            RolUsuario::Supervisor->value,
            RolUsuario::Tecnico->value,
            RolUsuario::Auxiliar->value,
            RolUsuario::IngenieroSoporte->value,
        ], true);
    }

    public function update(Usuario $user, Reporte $reporte): bool
    {
        if ($reporte->dependencia_id !== $user->dependencia_id) {
            return false;
        }

        // Solo el usuario que creó el reporte puede editarlo
        return (int) $reporte->creado_por === (int) $user->id;
    }

    public function delete(Usuario $user, Reporte $reporte): bool
    {
        return $this->update($user, $reporte);
    }

    public function conformidad(Usuario $user, Reporte $reporte): bool
    {
        if ($reporte->dependencia_id !== $user->dependencia_id) {
            return false;
        }

        return in_array((int) $user->rol, [RolUsuario::AdminTec->value], true);
    }
}
