<?php

namespace App\Http\Middleware;

use App\Models\ConfigPanelToken;
use App\Models\ConfigPanelUsuario;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autenticación independiente del panel de configuraciones de plataforma.
 * Totalmente separada de Sanctum, usuarios de empresas y SuperAdmin.
 */
class EnsureConfigPanelAuth
{
    public function handle(Request $request, Closure $next, string $tipoEsperado = ConfigPanelToken::TIPO_SESSION): Response
    {
        if (! Schema::hasTable('config_panel_tokens') || ! Schema::hasTable('config_panel_usuarios')) {
            return response()->json([
                'success' => false,
                'message' => 'El módulo de configuraciones aún no está migrado en la base de datos.',
            ], 503);
        }

        $plainToken = trim((string) ($request->header('X-Config-Token') ?: $request->bearerToken() ?: ''));

        if ($plainToken === '') {
            return response()->json([
                'success' => false,
                'message' => 'Sesión de configuración requerida.',
            ], 401);
        }

        $token = ConfigPanelToken::with('usuario')
            ->where('token_hash', hash('sha256', $plainToken))
            ->where('tipo', $tipoEsperado)
            ->first();

        if (! $token || ! $token->estaVigente()) {
            if ($token) {
                $token->delete();
            }

            return response()->json([
                'success' => false,
                'message' => 'Tu sesión de configuración expiró o no es válida.',
            ], 401);
        }

        $usuario = $token->usuario;

        if (! $usuario instanceof ConfigPanelUsuario || ! $usuario->activo) {
            return response()->json([
                'success' => false,
                'message' => 'Cuenta de configuración inactiva.',
            ], 401);
        }

        if ($tipoEsperado === ConfigPanelToken::TIPO_SESSION && $usuario->es_un_solo_uso) {
            return response()->json([
                'success' => false,
                'message' => 'Debes crear tu usuario y contraseña definitivos antes de acceder.',
                'requiere_cambio_inicial' => true,
            ], 403);
        }

        if ($tipoEsperado === ConfigPanelToken::TIPO_SETUP && (! $usuario->es_un_solo_uso || $usuario->usado_en !== null)) {
            return response()->json([
                'success' => false,
                'message' => 'El acceso inicial de un solo uso ya fue utilizado.',
            ], 403);
        }

        $token->forceFill(['last_used_at' => now()])->save();

        $request->attributes->set('config_panel_usuario', $usuario);
        $request->attributes->set('config_panel_token', $token);

        return $next($request);
    }
}

