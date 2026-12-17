<?php

namespace App\Enums;

enum RolUsuario: int
{
    case Cliente = 0;
    case AdminTec = 1;
    case Supervisor = 2;
    case Tecnico = 3;
    case SuperAdmin = 4;
    case Auxiliar = 5;
    case IngenieroSoporte = 6;

    public function label(): string
    {
        return match ($this) {
            self::Cliente => 'Cliente',
            self::AdminTec => 'AdminTec',
            self::Supervisor => 'Supervisor',
            self::Tecnico => 'Tecnico',
            self::SuperAdmin => 'SuperAdmin',
            self::Auxiliar => 'Auxiliar',
            self::IngenieroSoporte => 'IngenieroSoporte',
        };
    }

    public static function fromInt(int $value): self
    {
        return self::from($value);
    }

    public function isAdmin(): bool
    {
        return $this === self::AdminTec;
    }

    public function isSupervisor(): bool
    {
        return $this === self::Supervisor;
    }

    public function isSuperAdmin(): bool
    {
        return $this === self::SuperAdmin;
    }

    public function isTecnicoLike(): bool
    {
        return in_array($this, [
            self::AdminTec,
            self::Supervisor,
            self::Tecnico,
            self::Auxiliar,
            self::IngenieroSoporte,
        ], true);
    }
}
