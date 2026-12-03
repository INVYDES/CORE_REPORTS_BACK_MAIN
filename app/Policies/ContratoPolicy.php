<?php

namespace App\Policies;

use App\Enums\RolUsuario;
use App\Models\Contrato;
use App\Models\Usuario;

class ContratoPolicy
{
    private function esAdmin(Usuario $user): bool
    {
        return in_array((int) $user->rol, [RolUsuario::AdminTecnico->value, RolUsuario::AdminComercial->value], true);
    }

    public function viewAny(Usuario $user): bool
    {
        return $user->dependencia_id !== null;
    }

    public function view(Usuario $user, Contrato $contrato): bool
    {
        return (int) $user->dependencia_id === (int) $contrato->dependencia_id;
    }

    public function create(Usuario $user): bool
    {
        return $this->esAdmin($user);
    }

    public function update(Usuario $user, Contrato $contrato): bool
    {
        return $this->esAdmin($user) && (int) $user->dependencia_id === (int) $contrato->dependencia_id;
    }

    public function delete(Usuario $user, Contrato $contrato): bool
    {
        return $this->esAdmin($user) && (int) $user->dependencia_id === (int) $contrato->dependencia_id;
    }
}

