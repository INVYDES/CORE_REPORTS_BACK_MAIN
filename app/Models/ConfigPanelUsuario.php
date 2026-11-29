<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConfigPanelUsuario extends Model
{
    protected $table = 'config_panel_usuarios';

    protected $fillable = [
        'usuario',
        'nombre',
        'password',
        'es_un_solo_uso',
        'usado_en',
        'activo',
        'ultimo_acceso',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'es_un_solo_uso' => 'boolean',
        'activo' => 'boolean',
        'usado_en' => 'datetime',
        'ultimo_acceso' => 'datetime',
    ];

    public function tokens(): HasMany
    {
        return $this->hasMany(ConfigPanelToken::class, 'config_panel_usuario_id');
    }
}

