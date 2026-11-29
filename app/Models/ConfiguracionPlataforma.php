<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionPlataforma extends Model
{
    protected $table = 'configuracion_plataforma';

    protected $fillable = [
        'clave',
        'grupo',
        'valor',
        'cifrado',
        'actualizado_por',
    ];

    protected $casts = [
        'cifrado' => 'boolean',
    ];
}

