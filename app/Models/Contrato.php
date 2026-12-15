<?php

namespace App\Models;

use App\Traits\BelongsToDependencia;
use App\Traits\RegistraBitacora;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * @property int $id
 * @property int $dependencia_id
 * @property int|null $area_id
 * @property string $tipo
 * @property string $numero
 * @property string|null $descripcion
 * @property int $cantidad_partidas
 * @property string $estatus
 */
class Contrato extends Model
{
    use BelongsToDependencia, RegistraBitacora, SoftDeletes;

    protected $table = 'contratos';

    protected $fillable = [
        'dependencia_id',
        'area_id',
        'tipo',
        'numero',
        'descripcion',
        'cantidad_partidas',
        'estatus',
    ];

    protected $casts = [
        'cantidad_partidas' => 'integer',
    ];

    private static bool $schemaEnsured = false;

    /**
     * Garantiza que la tabla `contratos` y las columnas de enlace en `servicios` y `tickets`
     * existan incluso en despliegues SFTP sin acceso a consola artisan.
     */
    public static function ensureSchema(): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        try {
            if (! Schema::hasTable('contratos')) {
                Schema::create('contratos', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('dependencia_id')->index();
                    $table->unsignedBigInteger('area_id')->nullable()->index();
                    $table->string('tipo', 20)->default('contrato');
                    $table->string('numero', 100);
                    $table->text('descripcion')->nullable();
                    $table->unsignedInteger('cantidad_partidas')->default(1);
                    $table->string('estatus', 20)->default('activo');
                    $table->timestamps();
                    $table->softDeletes();

                    $table->index(['dependencia_id', 'numero']);
                });
            }

            if (Schema::hasTable('servicios') && ! Schema::hasColumn('servicios', 'contrato_id')) {
                Schema::table('servicios', function (Blueprint $table): void {
                    $table->unsignedBigInteger('contrato_id')->nullable()->after('equipo_id')->index();
                    $table->unsignedInteger('partida_numero')->nullable()->after('contrato_id');
                });
            }

            if (Schema::hasTable('tickets') && ! Schema::hasColumn('tickets', 'contrato_id')) {
                Schema::table('tickets', function (Blueprint $table): void {
                    $table->unsignedBigInteger('contrato_id')->nullable()->after('equipo_id')->index();
                    $table->unsignedInteger('partida_numero')->nullable()->after('contrato_id');
                });
            }

            if (Schema::hasTable('reportes') && ! Schema::hasColumn('reportes', 'contrato_id')) {
                Schema::table('reportes', function (Blueprint $table): void {
                    $table->unsignedBigInteger('contrato_id')->nullable()->after('equipo_id')->index();
                    $table->unsignedInteger('partida_numero')->nullable()->after('contrato_id');
                });
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return HasMany<Servicio, $this> */
    public function servicios(): HasMany
    {
        return $this->hasMany(Servicio::class, 'contrato_id');
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'contrato_id');
    }
}

