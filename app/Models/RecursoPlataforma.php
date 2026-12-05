<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * @property int $id
 * @property string $tipo
 * @property string $titulo
 * @property string|null $descripcion
 * @property string|null $contenido
 * @property string|null $url
 * @property string|null $archivo_ruta
 * @property string|null $archivo_nombre
 * @property \Illuminate\Support\Carbon|null $fecha_evento
 * @property string|null $lugar_evento
 * @property bool $publicado
 * @property int $orden
 */
class RecursoPlataforma extends Model
{
    protected $table = 'recursos_plataforma';

    protected $fillable = [
        'tipo',
        'titulo',
        'descripcion',
        'contenido',
        'url',
        'archivo_ruta',
        'archivo_nombre',
        'fecha_evento',
        'lugar_evento',
        'publicado',
        'orden',
    ];

    protected $casts = [
        'fecha_evento' => 'datetime',
        'publicado' => 'boolean',
        'orden' => 'integer',
    ];

    protected $appends = ['archivo_url'];

    private static bool $schemaEnsured = false;

    public static function ensureSchema(): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        try {
            if (! Schema::hasTable('recursos_plataforma')) {
                Schema::create('recursos_plataforma', function (Blueprint $table): void {
                    $table->id();
                    $table->string('tipo', 30)->index();
                    $table->string('titulo', 200);
                    $table->text('descripcion')->nullable();
                    $table->longText('contenido')->nullable();
                    $table->string('url', 500)->nullable();
                    $table->string('archivo_ruta', 500)->nullable();
                    $table->string('archivo_nombre', 255)->nullable();
                    $table->dateTime('fecha_evento')->nullable();
                    $table->string('lugar_evento', 200)->nullable();
                    $table->boolean('publicado')->default(true)->index();
                    $table->integer('orden')->default(0);
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function getArchivoUrlAttribute(): ?string
    {
        if (! $this->archivo_ruta) {
            return null;
        }

        return Storage::disk('public')->url($this->archivo_ruta);
    }
}

