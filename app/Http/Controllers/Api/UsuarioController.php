<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dependencia;
use App\Models\Usuario;
use App\Services\LicenciaService;
use App\Traits\EnsuresDependencia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class UsuarioController extends Controller
{
    use EnsuresDependencia;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();
        $depId = $user?->dependencia_id;

        $q = Usuario::query();
        if ($depId) {
            $q->where('dependencia_id', $depId);
        }

        if ($request->filled('rol')) {
            $q->where('rol', (int) $request->rol);
        }
        if ($request->filled('estado')) {
            $q->where('estado', $request->boolean('estado'));
        }
        if ($request->filled('search')) {
            $s = $request->string('search');
            $q->where(fn ($qq) => $qq
                ->where('nombre', 'like', "%{$s}%")
                ->orWhere('apellidos', 'like', "%{$s}%")
                ->orWhere('email', 'like', "%{$s}%"));
        }

        return response()->json($q->orderBy('nombre')->paginate(min(max((int) $request->get('per_page', 15), 1), 100)));
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();

            if (! $user) {
                return response()->json(['message' => 'No autenticado.'], 401);
            }

            if (! $user->isAdminTec() && ! $user->isAdminCom()) {
                return response()->json(['message' => 'No tienes permisos para crear usuarios.'], 403);
            }

            if (! $user->dependencia_id) {
                return response()->json(['message' => 'Tu cuenta no pertenece a ninguna empresa.'], 422);
            }

            $data = $request->validate([
                'nombre' => 'required|string|max:100',
                'apellidos' => 'required|string|max:100',
                'email' => 'required|email|unique:usuarios,email',
                'password' => ['required', 'string', 'min:6'],
                'rol' => 'required|integer|in:1,2,3,5',
                'categoria_especialidad' => 'sometimes|nullable|string|max:100',
                'confirmar_cambio_admin' => 'sometimes|boolean',
                'password_admin' => 'sometimes|nullable|string|max:200',
            ]);

            // Obtener la dependencia de manera segura
            $depId = (int) $user->dependencia_id;
            $dep = $user->dependencia ?? Dependencia::find($depId);
            $rolesAdmin = [Usuario::ROLE_ADMIN_TEC, Usuario::ROLE_ADMIN_COM];
            $esNuevoAdmin = in_array((int) $data['rol'], $rolesAdmin, true);
            $rolFinal = $esNuevoAdmin
                ? Usuario::ROLE_ADMIN_TEC
                : ((int) $data['rol'] === Usuario::ROLE_AUXILIAR ? Usuario::ROLE_AUXILIAR : Usuario::ROLE_TECNICO);
            $transferirAdmin = false;

            if ($dep) {
                $limiteTecnicos = app(LicenciaService::class)->limiteTecnicos($dep);

                if ($esNuevoAdmin) {
                    $error = $this->errorLimiteAdmins($dep);
                    if ($error !== null) {
                        // Si ya existe un Coordinador (Admin), permitir traspaso automático solo con verificación en 2 pasos
                        if (empty($data['confirmar_cambio_admin'])) {
                            return response()->json([
                                'message' => $error,
                                'requiere_transferencia_admin' => true,
                                'errors' => ['rol' => [$error]],
                            ], 422);
                        }

                        if (empty($data['password_admin']) || ! Hash::check((string) $data['password_admin'], (string) $user->password)) {
                            return response()->json([
                                'message' => 'Contraseña del coordinador actual incorrecta. No se realizó el cambio de rol.',
                                'errors' => ['password_admin' => ['La contraseña actual es incorrecta.']],
                            ], 422);
                        }

                        // El coordinador anterior pasará a Técnico: validar que exista cupo de técnicos
                        if ($limiteTecnicos > 0) {
                            $conteoTecnicos = Usuario::where('dependencia_id', $depId)
                                ->whereNotIn('rol', $rolesAdmin)
                                ->count();
                            if ($conteoTecnicos >= $limiteTecnicos) {
                                return response()->json([
                                    'message' => 'No hay cupo libre de técnicos para convertir al coordinador actual en técnico (' . $limiteTecnicos . ' máx). Edita a un técnico existente para transferirle el rol de Coordinador.',
                                ], 422);
                            }
                        }

                        $transferirAdmin = true;
                    }
                } elseif ($limiteTecnicos > 0) {
                    // El límite de usuarios de la licencia aplica solo a técnicos/operativos (excluyendo administradores).
                    $conteoTecnicos = Usuario::where('dependencia_id', $depId)
                        ->whereNotIn('rol', $rolesAdmin)
                        ->count();
                    if ($conteoTecnicos >= $limiteTecnicos) {
                        return response()->json([
                            'message' => 'Límite de técnicos alcanzado para tu empresa (' . $limiteTecnicos . ' máx; el coordinador no cuenta en este límite).',
                        ], 422);
                    }
                }
            }

            // El usuario de acceso (`numero_empleado`) siempre es automático: {id_cliente}{consecutivo 3 dígitos} (ej. 11001, 11002...)
            $tieneColumnaCat = Schema::hasColumn('usuarios', 'categoria_especialidad');
            $categoriaEsp = (! $esNuevoAdmin && ! empty($data['categoria_especialidad']))
                ? trim((string) $data['categoria_especialidad'])
                : null;

            $usuario = DB::transaction(function () use ($data, $rolFinal, $depId, $transferirAdmin, $rolesAdmin, $tieneColumnaCat, $categoriaEsp): Usuario {
                if ($transferirAdmin) {
                    // Convertir al coordinador anterior automáticamente en Técnico
                    Usuario::where('dependencia_id', $depId)
                        ->whereIn('rol', $rolesAdmin)
                        ->update(['rol' => Usuario::ROLE_TECNICO]);
                }

                $codigoUsuario = Usuario::generarCodigoUsuario($depId, false);

                $attrs = [
                    'nombre' => $data['nombre'],
                    'apellidos' => $data['apellidos'],
                    'email' => $data['email'],
                    'email_verified_at' => now(),
                    'password' => Hash::make($data['password']),
                    'rol' => $rolFinal,
                    'numero_empleado' => $codigoUsuario,
                    'dependencia_id' => $depId,
                    'estado' => true,
                ];
                if ($tieneColumnaCat) {
                    $attrs['categoria_especialidad'] = $categoriaEsp;
                }

                return Usuario::create($attrs);
            });

            $resp = $usuario->toArray();
            if ($transferirAdmin) {
                $resp['transferencia_admin'] = true;
                $resp['sesion_cambio_a_tecnico'] = true;
            }

            return response()->json($resp, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'Error de validación: ' . implode(', ', array_map(fn ($errs) => implode(' ', $errs), $e->errors())),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al crear usuario: ' . $e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'Error al crear usuario. Intenta de nuevo.',
            ], 500);
        }
    }

    public function show(Usuario $usuario): JsonResponse
    {
        $this->authorize('view', $usuario);

        return response()->json($usuario);
    }

    public function update(Request $request, Usuario $usuario): JsonResponse
    {
        try {
            $user = $request->user() ?? auth('sanctum')->user() ?? auth()->user();

            if (! $user) {
                return response()->json(['message' => 'No autenticado.'], 401);
            }

            // Usuario no tiene global scope por dependencia: impedir modificar cuentas de otras empresas.
            if (
                (! $user->isAdminTec() && ! $user->isAdminCom()) ||
                (int) $usuario->dependencia_id !== (int) $user->dependencia_id
            ) {
                return response()->json(['message' => 'No tienes permisos para modificar este usuario.'], 403);
            }

            $data = $request->validate([
                'nombre' => 'sometimes|string|max:100',
                'apellidos' => 'sometimes|string|max:100',
                'email' => 'sometimes|email|unique:usuarios,email,'.$usuario->id,
                'password' => ['sometimes', 'nullable', 'string', 'min:6'],
                'rol' => 'sometimes|integer|in:1,2,3,5',
                'categoria_especialidad' => 'sometimes|nullable|string|max:100',
                'confirmar_cambio_admin' => 'sometimes|boolean',
                'password_admin' => 'sometimes|nullable|string|max:200',
                'estado' => 'sometimes|boolean',
            ]);

            // No se puede desactivar al último coordinador/administrador de la dependencia
            if (array_key_exists('estado', $data) && $data['estado'] === false && ($usuario->isAdminTec() || $usuario->isAdminCom())) {
                $otrosAdmins = Usuario::where('dependencia_id', $usuario->dependencia_id)
                    ->whereIn('rol', [Usuario::ROLE_ADMIN_TEC, Usuario::ROLE_ADMIN_COM])
                    ->where('id', '!=', $usuario->id)
                    ->where('estado', true)
                    ->count();
                if ($otrosAdmins === 0) {
                    return response()->json(['message' => 'No puedes desactivar al único Coordinador (Admin)'], 422);
                }
            }

            // Cambiar rol respeta los límites independientes y permite transferir el rol de Coordinador (Admin)
            // con verificación de 2 pasos (confirmación + contraseña del coordinador actual), convirtiendo
            // automáticamente al coordinador anterior en Técnico.
            $rolesAdmin = [Usuario::ROLE_ADMIN_TEC, Usuario::ROLE_ADMIN_COM];
            $transferirAdmin = false;

            if (array_key_exists('rol', $data)) {
                $nuevoEsAdmin = in_array((int) $data['rol'], $rolesAdmin, true);
                $actualEsAdmin = in_array((int) $usuario->rol, $rolesAdmin, true);
                $dep = $usuario->dependencia ?? Dependencia::find($usuario->dependencia_id);

                // Normalizar roles a Coordinador (1), Técnico (3) o Auxiliar (5)
                $data['rol'] = $nuevoEsAdmin
                    ? Usuario::ROLE_ADMIN_TEC
                    : ((int) $data['rol'] === Usuario::ROLE_AUXILIAR ? Usuario::ROLE_AUXILIAR : Usuario::ROLE_TECNICO);

                if ($nuevoEsAdmin && ! $actualEsAdmin) {
                    $hayOtroAdmin = Usuario::where('dependencia_id', $usuario->dependencia_id)
                        ->whereIn('rol', $rolesAdmin)
                        ->whereKeyNot($usuario->id)
                        ->exists();

                    if ($hayOtroAdmin) {
                        // Requiere verificación de 2 pasos: confirmación explícita + contraseña del coordinador actual
                        if (empty($data['confirmar_cambio_admin'])) {
                            $msg = 'Para asignar el rol de Coordinador (Admin) a este técnico debes completar la verificación de 2 pasos. El coordinador actual pasará automáticamente a Técnico.';

                            return response()->json([
                                'message' => $msg,
                                'requiere_transferencia_admin' => true,
                                'errors' => ['rol' => [$msg]],
                            ], 422);
                        }

                        if (empty($data['password_admin']) || ! Hash::check((string) $data['password_admin'], (string) $user->password)) {
                            return response()->json([
                                'message' => 'Contraseña del coordinador actual incorrecta. No se realizó el cambio de rol.',
                                'errors' => ['password_admin' => ['La contraseña actual es incorrecta.']],
                            ], 422);
                        }

                        $transferirAdmin = true;
                    } else {
                        $error = $dep ? $this->errorLimiteAdmins($dep, $usuario->id) : null;
                        if ($error !== null) {
                            return response()->json(['message' => $error, 'errors' => ['rol' => [$error]]], 422);
                        }
                    }
                } elseif (! $nuevoEsAdmin && $actualEsAdmin) {
                    // Impedir dejar la empresa sin Coordinador (Admin)
                    $otrosAdmins = Usuario::where('dependencia_id', $usuario->dependencia_id)
                        ->whereIn('rol', $rolesAdmin)
                        ->whereKeyNot($usuario->id)
                        ->where('estado', true)
                        ->count();
                    if ($otrosAdmins === 0) {
                        $msg = 'La empresa debe mantener un Coordinador (Admin). Para cambiar de coordinador, edita al técnico que asumirá el cargo y asígnale el rol de Coordinador (Admin).';

                        return response()->json(['message' => $msg, 'errors' => ['rol' => [$msg]]], 422);
                    }

                    $limiteTecnicos = $dep ? app(LicenciaService::class)->limiteTecnicos($dep) : 0;
                    if ($dep && $limiteTecnicos > 0) {
                        $conteoTecnicos = Usuario::where('dependencia_id', $dep->id)
                            ->whereNotIn('rol', $rolesAdmin)
                            ->whereKeyNot($usuario->id)
                            ->count();
                        if ($conteoTecnicos >= $limiteTecnicos) {
                            $msg = 'Límite de técnicos alcanzado para tu empresa (' . $limiteTecnicos . ' máx).';

                            return response()->json(['message' => $msg, 'errors' => ['rol' => [$msg]]], 422);
                        }
                    }
                }
            }

            unset($data['confirmar_cambio_admin'], $data['password_admin']);

            $rolResultante = array_key_exists('rol', $data) ? (int) $data['rol'] : (int) $usuario->rol;
            if (! Schema::hasColumn('usuarios', 'categoria_especialidad')) {
                unset($data['categoria_especialidad']);
            } elseif (in_array($rolResultante, $rolesAdmin, true)) {
                $data['categoria_especialidad'] = null;
            } elseif (array_key_exists('categoria_especialidad', $data)) {
                $catVal = trim((string) ($data['categoria_especialidad'] ?? ''));
                $data['categoria_especialidad'] = $catVal !== '' ? $catVal : null;
            }

            $tieneColumnaVerificado = Schema::hasColumn('usuarios', 'email_verified_at');

            if (array_key_exists('email', $data) && $data['email'] !== $usuario->email && $tieneColumnaVerificado) {
                $data['email_verified_at'] = $usuario->email_verified_at ?? now();
            }

            $cambioPassword = false;
            if (! empty($data['password'])) {
                $data['password'] = Hash::make($data['password']);
                $cambioPassword = true;
                if ($tieneColumnaVerificado) {
                    $data['email_verified_at'] = $usuario->email_verified_at ?? now();
                }
            } else {
                unset($data['password']);
            }

            $cambioRol = array_key_exists('rol', $data) && (int) $data['rol'] !== (int) $usuario->rol;
            $desactivado = array_key_exists('estado', $data) && $data['estado'] === false;
            $tokenActualId = $user->currentAccessToken()?->id;

            DB::transaction(function () use ($usuario, $user, $data, $transferirAdmin, $rolesAdmin, $cambioPassword, $cambioRol, $desactivado, $tokenActualId): void {
                if ($transferirAdmin) {
                    // El coordinador anterior pasa automáticamente a Técnico; el conteo neto de técnicos no cambia.
                    Usuario::where('dependencia_id', $usuario->dependencia_id)
                        ->whereIn('rol', $rolesAdmin)
                        ->whereKeyNot($usuario->id)
                        ->update(['rol' => Usuario::ROLE_TECNICO]);
                }

                $usuario->update($data);

                if ($desactivado) {
                    $usuario->tokens()->delete();
                } elseif ($cambioPassword || $cambioRol) {
                    if ((int) $usuario->id === (int) $user->id && $tokenActualId !== null) {
                        $usuario->tokens()->where('id', '!=', $tokenActualId)->delete();
                    } else {
                        $usuario->tokens()->delete();
                    }
                }
            });

            $resp = $usuario->fresh()->toArray();
            if ($transferirAdmin) {
                $resp['transferencia_admin'] = true;
                $resp['sesion_cambio_a_tecnico'] = (int) $user->id !== (int) $usuario->id;
            }

            return response()->json($resp);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'Error de validación: ' . implode(', ', array_map(fn ($errs) => implode(' ', $errs), $e->errors())),
                'errors' => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al actualizar usuario: ' . $e->getMessage());

            return response()->json([
                'message' => 'Error al actualizar usuario. Intenta de nuevo.',
            ], 500);
        }
    }

    public function destroy(Usuario $usuario): JsonResponse
    {
        try {
            $user = request()->user() ?? auth('sanctum')->user() ?? auth()->user();

            if (! $user) {
                return response()->json(['message' => 'No autenticado.'], 401);
            }

            if ($usuario->id === $user->id) {
                return response()->json(['message' => 'No puedes eliminar tu propia cuenta.'], 422);
            }

            if (
                (! $user->isAdminTec() && ! $user->isAdminCom()) ||
                (int) $usuario->dependencia_id !== (int) $user->dependencia_id
            ) {
                return response()->json(['message' => 'No tienes permisos para eliminar este usuario.'], 403);
            }

            // Archivar usuario (SoftDelete): se revocan sus sesiones, se desactiva para
            // que no pueda iniciar sesión ni ser asignado y desaparezca de Mi Perfil,
            // liberando su cupo de técnico mientras sus reportes históricos conservan su nombre.
            DB::transaction(function () use ($usuario): void {
                $usuario->tokens()->delete();
                $usuario->forceFill(['estado' => false])->save();
                $usuario->delete();
            });

            return response()->json([
                'message' => 'Usuario archivado. Su espacio quedó libre y sus reportes conservarán su nombre.',
                'archived' => true,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error al eliminar usuario: ' . $e->getMessage());

            return response()->json(['message' => 'Error al eliminar usuario. Intenta de nuevo.'], 500);
        }
    }

    /**
     * Mensaje de error si la empresa ya tiene todos los administradores que
     * permite su plan (1 administrador por plan, adicional a los técnicos).
     */
    private function errorLimiteAdmins(Dependencia $dep, ?int $excluirId = null): ?string
    {
        $limite = app(LicenciaService::class)->limiteAdmins($dep);
        $actuales = Usuario::where('dependencia_id', $dep->id)
            ->whereIn('rol', [Usuario::ROLE_ADMIN_TEC, Usuario::ROLE_ADMIN_COM])
            ->when($excluirId !== null, fn ($q) => $q->whereKeyNot($excluirId))
            ->count();

        if ($actuales < $limite) {
            return null;
        }

        $admins = $limite === 1 ? '1 administrador' : "{$limite} administradores";

        return "Tu plan permite {$admins} (adicional a tus técnicos); los demás usuarios deben ser técnicos.";
    }
}
