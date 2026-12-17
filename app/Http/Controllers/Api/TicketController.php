<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\Equipo;
use App\Models\Ticket;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class TicketController extends Controller
{
    private function authUser(Request $request): Usuario
    {
        $user = $request->user() ?? auth()->user();
        if (! $user instanceof Usuario) {
            abort(401, 'No autenticado.');
        }

        return $user;
    }

    private function ensureOwnDependencia(Request $request, Model $model): void
    {
        if ((int) $model->getAttribute('dependencia_id') !== (int) $this->authUser($request)->dependencia_id) {
            abort(403, 'El recurso no pertenece a tu dependencia.');
        }
    }

    private function resolveFk(Request $request, string $field, string $modelClass): ?int
    {
        $id = $request->input($field);
        if ($id === null || $id === '') {
            return null;
        }

        $depId = $this->authUser($request)->dependencia_id;
        $found = $modelClass::withoutGlobalScopes()
            ->where('dependencia_id', $depId)
            ->find((int) $id);

        if ($found === null) {
            return null;
        }

        return (int) $found->getKey();
    }

    private function generarFolioSecuencial(int $dependenciaId): string
    {
        // Bloquea la fila de la empresa (dentro de la transacción del alta) para
        // que dos altas simultáneas no calculen el mismo consecutivo.
        \App\Models\Dependencia::withoutGlobalScopes()->whereKey($dependenciaId)->lockForUpdate()->first();

        $ahora = now('America/Mexico_City');
        $prefijo = 'TKT-'.$ahora->format('ymd');
        $prefijoLegacy = 'TKT-'.$ahora->format('Ymd');

        $ultimos = Ticket::withoutGlobalScopes()
            ->where('dependencia_id', $dependenciaId)
            ->where(function ($q) use ($prefijo, $prefijoLegacy) {
                $q->where('folio', 'like', $prefijo.'-%')
                    ->orWhere('folio', 'like', $prefijoLegacy.'-%');
            })
            ->pluck('folio');

        $maxSecuencia = 0;
        foreach ($ultimos as $f) {
            $num = (int) substr((string) $f, -4);
            if ($num > $maxSecuencia) {
                $maxSecuencia = $num;
            }
        }

        return sprintf('%s-%04d', $prefijo, $maxSecuencia + 1);
    }

    private function sincronizarTicketsConReportesFinalizados(int $depId): void
    {
        try {
            $ahora = now('America/Mexico_City')->format('Y-m-d H:i:s');
            DB::table('tickets')
                ->where('dependencia_id', $depId)
                ->where('folio', 'like', 'TKT-20%')
                ->update([
                    'folio' => DB::raw("CONCAT('TKT-', SUBSTRING(folio, 7))"),
                ]);
            DB::table('tickets')
                ->where('dependencia_id', $depId)
                ->whereIn('estatus', ['abierto', 'en_proceso'])
                ->whereExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('reportes')
                        ->whereColumn('reportes.ticket_id', 'tickets.id')
                        ->where('reportes.estatus', 'finalizado')
                        ->whereNull('reportes.deleted_at');
                })
                ->update([
                    'estatus' => 'resuelto',
                    'fecha_atencion' => DB::raw("COALESCE(fecha_atencion, '{$ahora}')"),
                    'updated_at' => $ahora,
                ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function index(Request $request): JsonResponse
    {
        Contrato::ensureSchema();
        $user = $request->user() ?? auth()->user();
        // La sincronización hace UPDATEs: solo en la primera página, no en cada
        // página cuando el listado completo se recorre.
        if ($user && isset($user->dependencia_id) && (int) $request->get('page', 1) <= 1) {
            $this->sincronizarTicketsConReportesFinalizados((int) $user->dependencia_id);
        }

        $q = Ticket::with(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']);

        if ($user && (int) $user->rol === Usuario::ROLE_INGENIERO_SOPORTE) {
            $q->whereRaw('1 = 0');
        } elseif ($user && in_array((int) $user->rol, [Usuario::ROLE_SUPERVISOR, Usuario::ROLE_TECNICO, Usuario::ROLE_AUXILIAR], true)) {
            $q->where('usuario_asignado_id', $user->id);
        }

        if ($request->filled('estatus')) {
            $q->where('estatus', $request->string('estatus'));
        }
        if ($request->filled('prioridad')) {
            $q->where('prioridad', $request->string('prioridad'));
        }
        if ($request->filled('area_id')) {
            $q->where('area_id', (int) $request->area_id);
        }
        if ($request->filled('equipo_id')) {
            $q->where('equipo_id', (int) $request->equipo_id);
        }
        if ($request->boolean('sin_asignar')) {
            $q->whereNull('usuario_asignado_id');
        }
        if ($request->filled('usuario_asignado_id')) {
            $q->where('usuario_asignado_id', (int) $request->usuario_asignado_id);
        }
        if ($request->filled('search')) {
            $s = $request->string('search');
            $q->where(fn ($qq) => $qq
                ->where('folio', 'like', "%{$s}%")
                ->orWhere('asunto', 'like', "%{$s}%"));
        }

        // id como desempate: con fechas repetidas el orden no es estable y la
        // paginación por offset repetía u omitía registros entre páginas.
        return response()->json($q->orderByDesc('fecha_solicitud')->orderByDesc('id')->paginate(min(max((int) $request->get('per_page', 15), 1), 100)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'folio' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~'],
            'asunto' => 'required|string|max:200',
            'descripcion' => 'nullable|string',
            'solicitante' => 'nullable|string|max:150',
            'cargo' => 'nullable|string|max:150',
            'prioridad' => 'sometimes|in:alta,media,baja',
            'estatus' => 'sometimes|in:abierto,en_proceso,resuelto,cerrado',
            'fecha_limite' => 'nullable|date',
            'sla_horas' => 'nullable|integer|min:1',
            'usuario_asignado_id' => 'nullable|integer',
            'area_id' => 'nullable|integer',
            'equipo_id' => 'nullable|integer',
            'evidencias' => 'nullable|array|max:5',
            'evidencias.*' => 'nullable|string',
        ]);

        $user = $this->authUser($request);
        $depId = (int) $user->dependencia_id;

        $urlsEvidencias = [];
        $evidenciasInput = (array) ($request->input('evidencias', []));
        foreach ($evidenciasInput as $b64) {
            if (! is_string($b64)) {
                continue;
            }
            if (preg_match('#^data:image/(jpeg|jpg|png|webp);base64,(.+)$#is', $b64, $m)) {
                $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                $bytes = base64_decode($m[2], true);
                if ($bytes !== false) {
                    $path = 'evidencias_tickets/'.$depId.'/tkt_'.uniqid('int_', true).'.'.$ext;
                    try {
                        Storage::disk('public')->put($path, $bytes);
                        $urlsEvidencias[] = Storage::disk('public')->url($path);
                    } catch (\Throwable $e) {
                        Log::warning('No se pudo guardar imagen de evidencia de ticket: '.$e->getMessage());
                    }
                }
            }
        }

        unset($data['evidencias']);
        if (! empty($urlsEvidencias)) {
            $descBase = trim((string) ($data['descripcion'] ?? ''));
            $descBase .= "\n\nEvidencias Fotográficas Adjuntas:\n";
            foreach ($urlsEvidencias as $num => $url) {
                $n = $num + 1;
                $descBase .= "- Foto {$n}: {$url}\n";
            }
            $data['descripcion'] = trim($descBase);
        }

        $data['dependencia_id'] = $depId;
        $data['usuario_asignado_id'] = $this->resolveFk($request, 'usuario_asignado_id', Usuario::class);
        $data['area_id'] = $this->resolveFk($request, 'area_id', Area::class);
        $data['equipo_id'] = $this->resolveFk($request, 'equipo_id', Equipo::class);

        if ($data['usuario_asignado_id'] !== null) {
            $this->authorize('assign', Ticket::class);
            if ((int) Usuario::withoutGlobalScopes()->whereKey($data['usuario_asignado_id'])->value('rol') === Usuario::ROLE_INGENIERO_SOPORTE) {
                return response()->json(['message' => 'Un Ingeniero de Soporte no puede ser asignado a tickets; solo atiende servicios programados.'], 422);
            }
            if (Schema::hasColumn('tickets', 'categoria_especialidad')) {
                $data['categoria_especialidad'] = $this->categoriaEspecialidadDeUsuario((int) $data['usuario_asignado_id']);
            }
        }

        $data['estatus'] = $data['estatus'] ?? 'abierto';
        $data['prioridad'] = $data['prioridad'] ?? 'media';
        $data['fecha_solicitud'] = now('America/Mexico_City')->format('Y-m-d H:i:s');

        $ticket = DB::transaction(function () use ($data, $depId) {
            $folioActual = trim((string) ($data['folio'] ?? ''));
            if ($folioActual === '' || preg_match('/^TKT-\d{6}$/', $folioActual)) {
                $data['folio'] = $this->generarFolioSecuencial($depId);
            }

            $tkt = new Ticket;
            $tkt->forceFill($data);
            $tkt->save();

            return $tkt;
        });

        try {
            $bridge = base_path('ia_module/EventQueueBridge.php');
            if (is_file($bridge)) {
                require_once $bridge;
                \IaEventQueueBridge::enqueue($depId, 'ticket_creado', (int) $ticket->id, [
                    'folio' => $ticket->folio,
                    'asunto' => $ticket->asunto,
                    'descripcion' => mb_substr((string) ($ticket->descripcion ?? ''), 0, 1200),
                    'prioridad' => $ticket->prioridad,
                    'area_id' => $ticket->area_id,
                    'equipo_id' => $ticket->equipo_id,
                    'usuario_asignado_id' => $ticket->usuario_asignado_id,
                    'categoria_especialidad' => $ticket->categoria_especialidad ?? null,
                ]);
            }
        } catch (\Throwable) {
            // Aislamiento total: el módulo IA nunca debe afectar el alta de tickets
        }

        return response()->json($ticket->load(['asignado', 'area', 'equipo']), 201);
    }

    public function show(Request $request, Ticket $ticket): JsonResponse
    {
        Contrato::ensureSchema();
        $this->ensureOwnDependencia($request, $ticket);
        $this->sincronizarTicketsConReportesFinalizados((int) $ticket->dependencia_id);
        $ticket->refresh();

        return response()->json($ticket->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id', 'historial', 'reportes' => fn ($q) => $q->with('creador:id,nombre,apellidos')->orderBy('fecha_inicio')->orderBy('id')]));
    }

    private function ticketEstaCerrado(Ticket $ticket): bool
    {
        $est = strtolower((string) $ticket->estatus);
        if (in_array($est, ['resuelto', 'cerrado', 'finalizado'], true)) {
            return true;
        }

        return $ticket->reportes()->where('estatus', 'finalizado')->exists();
    }

    public function update(Request $request, Ticket $ticket): JsonResponse
    {
        $this->authorize('update', $ticket);

        $data = $request->validate([
            'asunto' => 'sometimes|string|max:200',
            'descripcion' => 'sometimes|nullable|string',
            'solicitante' => 'sometimes|nullable|string|max:150',
            'cargo' => 'sometimes|nullable|string|max:150',
            'prioridad' => 'sometimes|in:alta,media,baja',
            'estatus' => 'sometimes|in:abierto,en_proceso,resuelto,cerrado',
            'fecha_limite' => 'sometimes|nullable|date',
            'sla_horas' => 'sometimes|nullable|integer|min:1',
            'usuario_asignado_id' => 'sometimes|nullable|integer',
            'area_id' => 'sometimes|nullable|integer',
            'equipo_id' => 'sometimes|nullable|integer',
            'contrato_id' => 'sometimes|nullable|integer',
            'partida_numero' => 'sometimes|nullable|integer|min:1',
        ]);

        if (array_key_exists('usuario_asignado_id', $data)) {
            $nuevoAsignado = $this->resolveFk($request, 'usuario_asignado_id', Usuario::class);
            if ((int) ($ticket->usuario_asignado_id ?? 0) !== (int) ($nuevoAsignado ?? 0)) {
                if ($this->ticketEstaCerrado($ticket)) {
                    return response()->json([
                        'message' => 'No se puede reasignar un ticket que ya está resuelto o cerrado.',
                    ], 422);
                }
                if ($nuevoAsignado !== null) {
                    $this->authorize('assign', $ticket);
                }
            }
            $data['usuario_asignado_id'] = $nuevoAsignado;
            if ($nuevoAsignado !== null && Schema::hasColumn('tickets', 'categoria_especialidad')) {
                $catEsp = $this->categoriaEspecialidadDeUsuario($nuevoAsignado);
                if ($catEsp !== null) {
                    $data['categoria_especialidad'] = $catEsp;
                }
            }
        }
        if (array_key_exists('area_id', $data)) {
            $data['area_id'] = $this->resolveFk($request, 'area_id', Area::class);
        }
        if (array_key_exists('equipo_id', $data)) {
            $data['equipo_id'] = $this->resolveFk($request, 'equipo_id', Equipo::class);
        }
        if (array_key_exists('contrato_id', $data)) {
            $data['contrato_id'] = $this->resolveFk($request, 'contrato_id', Contrato::class);
            if ($data['contrato_id'] === null) {
                $data['partida_numero'] = null;
            }
        }
        $targetContratoId = array_key_exists('contrato_id', $data) ? $data['contrato_id'] : $ticket->contrato_id;
        if ($targetContratoId && array_key_exists('partida_numero', $data) && $data['partida_numero'] !== null) {
            $contrato = Contrato::withoutGlobalScopes()->find($targetContratoId);
            if ($contrato && (int) $data['partida_numero'] > (int) $contrato->cantidad_partidas) {
                return response()->json(['message' => 'La partida seleccionada excede las partidas del contrato.'], 422);
            }
        }

        $estatusPrevio = strtolower((string) $ticket->estatus);
        $ticket->forceFill($data)->save();

        try {
            $estatusNuevo = strtolower((string) $ticket->estatus);
            $cerrandoAhora = ! in_array($estatusPrevio, ['resuelto', 'cerrado'], true)
                && in_array($estatusNuevo, ['resuelto', 'cerrado'], true);
            if ($cerrandoAhora) {
                $bridge = base_path('ia_module/EventQueueBridge.php');
                if (is_file($bridge)) {
                    require_once $bridge;
                    $ultimoRep = $ticket->reportes()->latest('id')->first();
                    $notaCierre = $ultimoRep
                        ? trim((string) preg_replace('/\n?<!--CORE_META:[A-Za-z0-9+\/=]+-->\s*$/', '', (string) ($ultimoRep->desarrollo ?? '')))
                        : '';
                    \IaEventQueueBridge::enqueue((int) $ticket->dependencia_id, 'ticket_cerrado', (int) $ticket->id, [
                        'folio' => $ticket->folio,
                        'asunto' => $ticket->asunto,
                        'descripcion' => mb_substr((string) ($ticket->descripcion ?? ''), 0, 800),
                        'nota_cierre' => mb_substr($notaCierre, 0, 1200),
                        'area_id' => $ticket->area_id,
                        'equipo_id' => $ticket->equipo_id,
                        'usuario_asignado_id' => $ticket->usuario_asignado_id,
                        'minutos_trabajados' => $ultimoRep?->minutos_trabajados ?? null,
                    ]);
                }
            }
        } catch (\Throwable) {
            // Aislamiento total: el módulo IA nunca debe afectar el cierre de tickets
        }

        return response()->json($ticket->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']));
    }

    public function asignarContrato(Request $request, Ticket $ticket): JsonResponse
    {
        Contrato::ensureSchema();
        $this->authorize('update', $ticket);
        if (! in_array((int) $this->authUser($request)->rol, [1, 2, 4], true)) {
            return response()->json(['message' => 'Solo administradores pueden asignar contrato, OC u OT.'], 403);
        }

        $data = $request->validate([
            'contrato_id' => 'nullable|integer',
            'partida_numero' => 'nullable|integer|min:1',
        ]);

        $contratoId = $this->resolveFk($request, 'contrato_id', Contrato::class);
        $partida = $contratoId ? ($data['partida_numero'] ?? 1) : null;

        if ($contratoId !== null) {
            $contrato = Contrato::withoutGlobalScopes()->find($contratoId);
            if ($contrato && $partida > (int) $contrato->cantidad_partidas) {
                return response()->json(['message' => 'La partida seleccionada excede las partidas del contrato.'], 422);
            }
        }

        $ticket->forceFill([
            'contrato_id' => $contratoId,
            'partida_numero' => $partida,
        ])->save();

        return response()->json($ticket->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']));
    }

    public function destroy(Ticket $ticket): JsonResponse
    {
        $this->authorize('delete', $ticket);
        $ticket->delete();

        return response()->json(['message' => 'deleted']);
    }

    public function asignar(Request $request, Ticket $ticket): JsonResponse
    {
        $this->authorize('assign', $ticket);

        if ($this->ticketEstaCerrado($ticket)) {
            return response()->json([
                'message' => 'No se puede reasignar un ticket que ya está resuelto o cerrado.',
            ], 422);
        }

        $request->validate([
            'usuario_asignado_id' => 'required|integer',
        ]);

        $usuarioId = $this->resolveFk($request, 'usuario_asignado_id', Usuario::class);
        if ($usuarioId === null) {
            return response()->json(['message' => 'El usuario a asignar no existe en tu dependencia.'], 422);
        }
        if ((int) Usuario::withoutGlobalScopes()->whereKey($usuarioId)->value('rol') === Usuario::ROLE_INGENIERO_SOPORTE) {
            return response()->json(['message' => 'Un Ingeniero de Soporte no puede ser asignado a tickets; solo atiende servicios programados.'], 422);
        }

        $categoriaEsp = Schema::hasColumn('tickets', 'categoria_especialidad')
            ? $this->categoriaEspecialidadDeUsuario($usuarioId)
            : null;

        $ticket = DB::transaction(function () use ($ticket, $usuarioId, $categoriaEsp) {
            $updateData = [
                'usuario_asignado_id' => $usuarioId,
                'estatus' => $ticket->estatus === 'abierto' ? 'en_proceso' : $ticket->estatus,
            ];
            if ($categoriaEsp !== null) {
                $updateData['categoria_especialidad'] = $categoriaEsp;
            }
            $ticket->update($updateData);

            try {
                \App\Models\Notificacion::create([
                    'dependencia_id' => $ticket->dependencia_id,
                    'tipo' => 'ticket_asignado',
                    'referencia_tipo' => 'ticket',
                    'referencia_id' => $ticket->id,
                    'destinatario' => $ticket->asignado->email ?? '',
                    'usuario_id' => $usuarioId,
                    'asunto' => "Ticket {$ticket->folio} asignado",
                    'cuerpo' => "Se te asignó el ticket {$ticket->folio}: {$ticket->asunto}",
                    'estatus' => 'pendiente',
                ]);
            } catch (\Throwable $e) {
                report($e);
            }

            return $ticket;
        });

        return response()->json($ticket->load('asignado'));
    }

    public function tecnicos(Request $request): JsonResponse
    {
        try {
            $user = $this->authUser($request);
            $idEmpresa = $user->dependencia_id ?? $user->id_dependencia ?? 1;

            $tecnicos = Usuario::where('dependencia_id', $idEmpresa)
                ->where('estado', true)
                ->orderBy('nombre', 'asc')
                ->get()
                ->map(function ($u) use ($idEmpresa) {
                    $numEmp = $u->numero_empleado ?: ($idEmpresa.str_pad((string) $u->id, 3, '0', STR_PAD_LEFT));

                    return [
                        'id' => $u->id,
                        'idUsuario' => $u->id,
                        'id_usuario' => $u->id,
                        'idDependencia' => (int) $u->dependencia_id,
                        'dependencia_id' => (int) $u->dependencia_id,
                        'nombre' => $u->nombre,
                        'apellidos' => $u->apellidos ?: '',
                        'correo' => $u->email,
                        'email' => $u->email,
                        'rol' => (int) $u->rol,
                        'categoria_especialidad' => $u->categoria_especialidad ?? null,
                        'categoriaEspecialidad' => $u->categoria_especialidad ?? null,
                        'estado' => (bool) $u->estado,
                        'numeroEmpleado' => $numEmp,
                        'numero_empleado' => $u->numero_empleado,
                    ];
                });

            return response()->json([
                'ok' => true,
                'success' => true,
                'data' => $tecnicos,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error en TicketController::tecnicos: ' . $e->getMessage());

            return response()->json([
                'ok' => false,
                'success' => false,
                'message' => 'Error al obtener técnicos.',
            ], 500);
        }
    }

    private function categoriaEspecialidadDeUsuario(int $usuarioId): ?string
    {
        if (! Schema::hasColumn('usuarios', 'categoria_especialidad')) {
            return null;
        }
        $cat = Usuario::withTrashed()->whereKey($usuarioId)->value('categoria_especialidad');
        $catStr = trim((string) ($cat ?? ''));

        return $catStr !== '' ? $catStr : null;
    }
}
