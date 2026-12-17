<?php

namespace App\Models;

use App\Enums\RolUsuario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property int $dependencia_id
 * @property string|null $numero_empleado
 * @property int $rol
 * @property string $nombre
 * @property string $apellidos
 * @property string $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string $password
 * @property bool $estado
 * @property \Illuminate\Support\Carbon|null $ultimo_acceso
 * @property string|null $remember_token
 * @property string|null $current_device
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read Dependencia|null $dependencia
 */
class Usuario extends Authenticatable
{
    /** @use HasFactory<\Illuminate\Database\Eloquent\Factories\Factory<static>> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /** Constantes de rol (espejo del enum RolUsuario). */
    public const ROLE_CLIENTE = 0;

    public const ROLE_ADMIN_TEC = 1;

    public const ROLE_SUPERVISOR = 2;

    /** Alias histórico: rol 2 ahora corresponde a Supervisor. */
    public const ROLE_ADMIN_COM = 2;

    public const ROLE_TECNICO = 3;

    public const ROLE_SUPER_ADMIN = 4;

    public const ROLE_AUXILIAR = 5;

    public const ROLE_INGENIERO_SOPORTE = 6;

    public const ROLES_OPERATIVOS = [
        self::ROLE_SUPERVISOR,
        self::ROLE_TECNICO,
        self::ROLE_AUXILIAR,
        self::ROLE_INGENIERO_SOPORTE,
    ];

    protected $table = 'usuarios';

    protected $fillable = [
        'dependencia_id', 'numero_empleado', 'rol', 'categoria_especialidad', 'nombre', 'apellidos',
        'email', 'email_verified_at', 'password', 'estado', 'ultimo_acceso',
        'remember_token', 'current_device',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'ultimo_acceso' => 'datetime',
        'password' => 'hashed',
        'estado' => 'boolean',
        'rol' => 'integer',
    ];

    public function getIdUsuarioAttribute(): int
    {
        return $this->id;
    }

    public function getIdDependenciaAttribute(): ?int
    {
        return $this->dependencia_id;
    }

    public function getCorreoAttribute(): string
    {
        return $this->email;
    }

    /** @return BelongsTo<Dependencia, $this> */
    public function dependencia(): BelongsTo
    {
        return $this->belongsTo(Dependencia::class, 'dependencia_id');
    }

    /** @return HasMany<VerificacionCorreoToken, $this> */
    public function verificacionesCorreo(): HasMany
    {
        return $this->hasMany(VerificacionCorreoToken::class, 'usuario_id');
    }

    public function correoVerificado(): bool
    {
        return $this->email_verified_at !== null;
    }

    public function getRolEnumAttribute(): RolUsuario
    {
        return RolUsuario::from($this->rol);
    }

    public function hasRol(RolUsuario $rol): bool
    {
        return $this->rol === $rol->value;
    }

    public function isAdminTec(): bool
    {
        return $this->rol === RolUsuario::AdminTec->value;
    }

    public function isAdminCom(): bool
    {
        return false;
    }

    public function isSupervisor(): bool
    {
        return $this->rol === RolUsuario::Supervisor->value;
    }

    public function isTecnico(): bool
    {
        return $this->rol === RolUsuario::Tecnico->value;
    }

    public function isAuxiliar(): bool
    {
        return $this->rol === RolUsuario::Auxiliar->value;
    }

    public function isIngenieroSoporte(): bool
    {
        return $this->rol === RolUsuario::IngenieroSoporte->value;
    }

    public function isOperativo(): bool
    {
        return in_array((int) $this->rol, self::ROLES_OPERATIVOS, true);
    }

    /**
     * Genera automáticamente el código de acceso ("Usuario", almacenado en `numero_empleado`):
     *  - Primeros dígitos: identificador único del cliente (`dependencia_id`), ej. 11.
     *  - Siguientes 3 dígitos: consecutivo interno del cliente:
     *      - Admin inicial de cuenta nueva: `{dependencia_id}000` (ej. 11000)
     *      - Técnicos/usuarios subsecuentes: `{dependencia_id}001`, `{dependencia_id}002`, ... (ej. 11001, 11002)
     * Nunca reutiliza códigos de usuarios archivados (`withTrashed`) y garantiza unicidad global.
     */
    public static function generarCodigoUsuario(int $dependenciaId, bool $esAdminInicial = false): string
    {
        // Serializar la generación por empresa dentro de la transacción activa
        Dependencia::withoutGlobalScopes()->whereKey($dependenciaId)->lockForUpdate()->first();

        $prefix = (string) $dependenciaId;

        if ($esAdminInicial) {
            $codigoInicial = $prefix . '000';
            $existe = self::withTrashed()
                ->whereRaw('LOWER(numero_empleado) = ?', [mb_strtolower($codigoInicial)])
                ->exists();
            if (! $existe) {
                return $codigoInicial;
            }
        }

        $existentes = self::withTrashed()
            ->where('dependencia_id', $dependenciaId)
            ->whereNotNull('numero_empleado')
            ->pluck('numero_empleado');

        $pattern = '/^' . preg_quote($prefix, '/') . '(\d{3,})$/';
        $maxSeq = 0;
        foreach ($existentes as $ne) {
            $valor = trim((string) $ne);
            if (preg_match($pattern, $valor, $m) === 1) {
                $seq = (int) $m[1];
                if ($seq > $maxSeq) {
                    $maxSeq = $seq;
                }
            }
        }

        $nextSeq = max(1, $maxSeq + 1);
        do {
            $codigo = $prefix . str_pad((string) $nextSeq, 3, '0', STR_PAD_LEFT);
            $nextSeq++;
        } while (self::withTrashed()
            ->whereRaw('LOWER(numero_empleado) = ?', [mb_strtolower($codigo)])
            ->exists());

        return $codigo;
    }

    public function isCliente(): bool
    {
        return $this->rol === RolUsuario::Cliente->value;
    }

    public function isSuperAdmin(): bool
    {
        return $this->rol === RolUsuario::SuperAdmin->value;
    }

    /**
     * Solo usuarios activos.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('estado', true);
    }

    /**
     * Filtra por uno o varios roles.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeByRole(Builder $query, int ...$roles): Builder
    {
        return $query->whereIn('rol', $roles);
    }

    /**
     * Usuarios de rol administrativo (técnico o comercial).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAdmins(Builder $query): Builder
    {
        return $query->whereIn('rol', [self::ROLE_ADMIN_TEC, self::ROLE_ADMIN_COM]);
    }
}
