<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConfigPanelToken extends Model
{
    public const TIPO_SETUP = 'setup';

    public const TIPO_SESSION = 'session';

    protected $table = 'config_panel_tokens';

    protected $fillable = [
        'config_panel_usuario_id',
        'token_hash',
        'tipo',
        'ip_address',
        'user_agent',
        'expires_at',
        'last_used_at',
    ];

    protected $casts = [
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(ConfigPanelUsuario::class, 'config_panel_usuario_id');
    }

    public function estaVigente(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isFuture();
    }
}

