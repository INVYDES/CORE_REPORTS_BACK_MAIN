<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Configuración de cobro de la plataforma (fila única).
 *
 * @property string $ambiente
 * @property bool $pagos_habilitados
 * @property string|null $access_token_produccion
 * @property string|null $webhook_secret_produccion
 * @property string|null $collector_id_produccion
 * @property array|null $cuenta_produccion
 * @property string|null $access_token_pruebas
 * @property string|null $webhook_secret_pruebas
 * @property string|null $collector_id_pruebas
 * @property array|null $cuenta_pruebas
 */
class ConfiguracionPago extends Model
{
    protected $table = 'configuracion_pagos';

    public const AMBIENTES = ['produccion', 'pruebas'];

    protected $fillable = [
        'ambiente', 'pagos_habilitados',
        'access_token_produccion', 'webhook_secret_produccion', 'collector_id_produccion', 'cuenta_produccion',
        'access_token_pruebas', 'webhook_secret_pruebas', 'collector_id_pruebas', 'cuenta_pruebas',
        'public_key_produccion', 'public_key_pruebas',
        'paypal_habilitado',
        'paypal_client_id_produccion', 'paypal_secret_produccion', 'paypal_cuenta_produccion',
        'paypal_client_id_pruebas', 'paypal_secret_pruebas', 'paypal_cuenta_pruebas',
        'actualizado_por',
    ];

    /** Nunca se serializan los secretos. */
    protected $hidden = [
        'access_token_produccion', 'webhook_secret_produccion',
        'access_token_pruebas', 'webhook_secret_pruebas',
        'paypal_secret_produccion', 'paypal_secret_pruebas',
    ];

    protected $casts = [
        'pagos_habilitados' => 'boolean',
        'access_token_produccion' => 'encrypted',
        'webhook_secret_produccion' => 'encrypted',
        'access_token_pruebas' => 'encrypted',
        'webhook_secret_pruebas' => 'encrypted',
        'cuenta_produccion' => 'array',
        'cuenta_pruebas' => 'array',
        'paypal_habilitado' => 'boolean',
        'paypal_secret_produccion' => 'encrypted',
        'paypal_secret_pruebas' => 'encrypted',
        'paypal_cuenta_produccion' => 'array',
        'paypal_cuenta_pruebas' => 'array',
    ];
}
