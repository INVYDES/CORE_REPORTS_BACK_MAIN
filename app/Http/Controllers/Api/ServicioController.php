<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\Equipo;
use App\Models\Servicio;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ServicioController extends Controller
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
        $prefijo = 'SRV-'.$ahora->format('ymd');
        $prefijoLegacy = 'SRV-'.$ahora->format('Ymd');

        $ultimos = Servicio::withoutGlobalScopes()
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

    private function sincronizarServiciosConReportesFinalizados(int $depId): void
    {
        try {
            $ahora = now('America/Mexico_City')->format('Y-m-d H:i:s');
            DB::table('servicios')
                ->where('dependencia_id', $depId)
                ->where('folio', 'like', 'SRV-20%')
                ->update([
                    'folio' => DB::raw("CONCAT('SRV-', SUBSTRING(folio, 7))"),
                ]);
            DB::table('servicios')
                ->where('dependencia_id', $depId)
                ->whereIn('estatus', ['programado', 'en_proceso', 'vencido'])
                ->whereExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('reportes')
                        ->whereColumn('reportes.servicio_id', 'servicios.id')
                        ->where('reportes.estatus', 'finalizado')
                        ->whereNull('reportes.deleted_at');
                })
                ->update([
                    'estatus' => 'realizado',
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
        if ($user && isset($user->dependencia_id) && (int) $request->get('page', 1) <= 1) {
            $this->sincronizarServiciosConReportesFinalizados((int) $user->dependencia_id);
        }

        $q = Servicio::with(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']);

        if ($user && in_array((int) $user->rol, Usuario::ROLES_OPERATIVOS, true)) {
            $q->where('usuario_asignado_id', $user->id);
        }

        if ($request->filled('estatus')) {
            $q->where('estatus', $request->string('estatus'));
        }
        if ($request->filled('categoria')) {
            $q->where('categoria', $request->string('categoria'));
        }
        if ($request->filled('prioridad')) {
            $q->where('prioridad', $request->string('prioridad'));
        }
        if ($request->filled('area_id')) {
            $q->where('area_id', (int) $request->get('area_id'));
        }
        if ($request->filled('search')) {
            $s = $request->string('search');
            $q->where(fn ($qq) => $qq
                ->where('folio', 'like', "%{$s}%")
                ->orWhere('asunto', 'like', "%{$s}%"));
        }

        return response()->json($q->orderBy('fecha_vencimiento')->orderBy('id')->paginate(min(max((int) $request->get('per_page', 15), 1), 100)));
    }

    public function store(Request $request): JsonResponse
    {
        Contrato::ensureSchema();
        Servicio::ensureSchema();
        $this->authorize('create', Servicio::class);

        if ($request->filled('prioridad')) {
            $request->merge(['prioridad' => strtolower((string) $request->input('prioridad'))]);
        }

        $data = $request->validate([
            'folio' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~'],
            'asunto' => 'required|string|max:200',
            'descripcion' => 'nullable|string',
            'categoria' => 'nullable|in:preventivo,correctivo,instalacion,mejora,diagnostico,construccion,puesta_en_marcha',
            'fecha_asignacion' => 'nullable|date',
            'fecha_vencimiento' => 'nullable|date',
            'prioridad' => 'nullable|in:alta,media,baja',
            'solicitante' => 'nullable|string|max:150',
            'cargo' => 'nullable|string|max:150',
            'usuario_asignado_id' => 'nullable|integer',
            'area_id' => 'nullable|integer',
            'equipo_id' => 'nullable|integer',
            'contrato_id' => 'nullable|integer',
            'partida_numero' => 'nullable|integer|min:1',
        ]);

        $user = $this->authUser($request);
        $depId = (int) $user->dependencia_id;

        $data['dependencia_id'] = $depId;
        $data['usuario_asignado_id'] = $this->resolveFk($request, 'usuario_asignado_id', Usuario::class);
        if ($data['usuario_asignado_id'] !== null && Schema::hasColumn('servicios', 'categoria_especialidad')) {
            $data['categoria_especialidad'] = $this->categoriaEspecialidadDeUsuario((int) $data['usuario_asignado_id']);
        }
        $data['area_id'] = $this->resolveFk($request, 'area_id', Area::class);
        $data['equipo_id'] = $this->resolveFk($request, 'equipo_id', Equipo::class);
        $data['contrato_id'] = $this->resolveFk($request, 'contrato_id', Contrato::class);
        if ($data['contrato_id'] === null) {
            $data['partida_numero'] = null;
        } else {
            $contrato = Contrato::withoutGlobalScopes()->find($data['contrato_id']);
            if ($contrato && ! empty($data['partida_numero']) && (int) $data['partida_numero'] > (int) $contrato->cantidad_partidas) {
                return response()->json(['message' => 'La partida seleccionada excede las partidas del contrato.'], 422);
            }
        }
        $data['estatus'] = $data['estatus'] ?? 'programado';

        $servicio = DB::transaction(function () use ($data, $depId) {
            $folioActual = trim((string) ($data['folio'] ?? ''));
            if ($folioActual === '' || preg_match('/^SRV-\d{6}$/', $folioActual)) {
                $data['folio'] = $this->generarFolioSecuencial($depId);
            }

            $srv = new Servicio;
            $srv->forceFill($data);
            $srv->save();

            return $srv;
        });

        if ($servicio->usuario_asignado_id) {
            $this->notificarAsignacion($servicio, (int) $servicio->usuario_asignado_id);
        }

        try {
            $bridge = base_path('ia_module/EventQueueBridge.php');
            if (is_file($bridge)) {
                require_once $bridge;
                \IaEventQueueBridge::enqueue($depId, 'servicio_creado', (int) $servicio->id, [
                    'folio' => $servicio->folio,
                    'asunto' => $servicio->asunto,
                    'descripcion' => mb_substr((string) ($servicio->descripcion ?? ''), 0, 1200),
                    'categoria' => $servicio->categoria,
                    'prioridad' => $servicio->prioridad,
                    'area_id' => $servicio->area_id,
                    'equipo_id' => $servicio->equipo_id,
                    'usuario_asignado_id' => $servicio->usuario_asignado_id,
                    'categoria_especialidad' => $servicio->categoria_especialidad ?? null,
                ]);
            }
        } catch (\Throwable) {
            // Aislamiento total: el módulo IA nunca debe afectar el alta de servicios
        }

        return response()->json($servicio->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']), 201);
    }

    public function importar(Request $request): JsonResponse
    {
        Servicio::ensureSchema();
        $payload = $request->validate([
            'servicios' => 'required|array|min:1|max:250',
            'servicios.*.asunto' => 'required|string|max:200',
            'servicios.*.descripcion' => 'nullable|string',
            'servicios.*.categoria' => 'nullable|in:preventivo,correctivo,instalacion,mejora,diagnostico,construccion,puesta_en_marcha',
            'servicios.*.fecha_asignacion' => 'nullable|date',
            'servicios.*.fecha_vencimiento' => 'nullable|date',
            'servicios.*.prioridad' => 'nullable|in:alta,media,baja',
            'servicios.*.solicitante' => 'nullable|string|max:150',
            'servicios.*.cargo' => 'nullable|string|max:150',
            'servicios.*.usuario_asignado_id' => 'nullable|integer',
            'servicios.*.area_id' => 'nullable|integer',
            'servicios.*.equipo_id' => 'nullable|integer',
            'servicios.*.contrato_id' => 'nullable|integer',
            'servicios.*.partida_numero' => 'nullable|integer|min:1',
        ]);

        $user = $this->authUser($request);
        $depId = (int) $user->dependencia_id;
        $hasEspCol = Schema::hasColumn('servicios', 'categoria_especialidad');

        $creados = DB::transaction(function () use ($payload, $depId, $hasEspCol): array {
            $lista = [];
            foreach ($payload['servicios'] as $item) {
                $uid = ! empty($item['usuario_asignado_id'])
                    ? Usuario::withoutGlobalScopes()->where('dependencia_id', $depId)->whereKey((int) $item['usuario_asignado_id'])->value('id')
                    : null;
                $areaId = ! empty($item['area_id'])
                    ? Area::withoutGlobalScopes()->where('dependencia_id', $depId)->whereKey((int) $item['area_id'])->value('id')
                    : null;
                $equipoId = ! empty($item['equipo_id'])
                    ? Equipo::withoutGlobalScopes()->where('dependencia_id', $depId)->whereKey((int) $item['equipo_id'])->value('id')
                    : null;
                $contratoId = ! empty($item['contrato_id'])
                    ? Contrato::withoutGlobalScopes()->where('dependencia_id', $depId)->whereKey((int) $item['contrato_id'])->value('id')
                    : null;

                $partida = $contratoId && ! empty($item['partida_numero']) ? (int) $item['partida_numero'] : null;

                $row = [
                    'dependencia_id' => $depId,
                    'folio' => $this->generarFolioSecuencial($depId),
                    'asunto' => mb_substr(trim((string) $item['asunto']), 0, 200),
                    'descripcion' => $item['descripcion'] ?? null,
                    'categoria' => $item['categoria'] ?? 'preventivo',
                    'fecha_asignacion' => $item['fecha_asignacion'] ?? null,
                    'fecha_vencimiento' => $item['fecha_vencimiento'] ?? null,
                    'prioridad' => $item['prioridad'] ?? 'media',
                    'solicitante' => $item['solicitante'] ?? null,
                    'cargo' => $item['cargo'] ?? null,
                    'usuario_asignado_id' => $uid ? (int) $uid : null,
                    'area_id' => $areaId ? (int) $areaId : null,
                    'equipo_id' => $equipoId ? (int) $equipoId : null,
                    'contrato_id' => $contratoId ? (int) $contratoId : null,
                    'partida_numero' => $partida,
                    'estatus' => 'programado',
                ];
                if ($hasEspCol && $row['usuario_asignado_id']) {
                    $row['categoria_especialidad'] = $this->categoriaEspecialidadDeUsuario($row['usuario_asignado_id']);
                }

                $srv = new Servicio;
                $srv->forceFill($row);
                $srv->save();
                $lista[] = $srv;
            }

            return $lista;
        });

        foreach ($creados as $srv) {
            if ($srv->usuario_asignado_id) {
                $this->notificarAsignacion($srv, (int) $srv->usuario_asignado_id);
            }
        }

        return response()->json([
            'message' => count($creados).' servicios programados importados correctamente.',
            'count' => count($creados),
            'data' => collect($creados)->map(fn (Servicio $s) => ['id' => $s->id, 'folio' => $s->folio]),
        ], 201);
    }

    public function show(Request $request, Servicio $servicio): JsonResponse
    {
        Contrato::ensureSchema();
        $this->ensureOwnDependencia($request, $servicio);
        $this->sincronizarServiciosConReportesFinalizados((int) $servicio->dependencia_id);
        $servicio->refresh();

        return response()->json($servicio->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id', 'historial', 'reportes' => fn ($q) => $q->with('creador:id,nombre,apellidos')->orderBy('fecha_inicio')->orderBy('id')]));
    }

    private function servicioEstaCerrado(Servicio $servicio): bool
    {
        $est = strtolower((string) $servicio->estatus);
        if (in_array($est, ['realizado', 'finalizado', 'completado', 'cerrado'], true)) {
            return true;
        }

        return $servicio->reportes()->where('estatus', 'finalizado')->exists();
    }

    public function update(Request $request, Servicio $servicio): JsonResponse
    {
        $user = $this->authUser($request);
        if ($user->isSupervisor() && $request->has('usuario_asignado_id') && count(array_diff(array_keys($request->all()), ['usuario_asignado_id', '_method'])) === 0) {
            $this->authorize('assign', $servicio);
        } else {
            $this->authorize('update', $servicio);
        }

        Servicio::ensureSchema();
        if ($request->filled('prioridad')) {
            $request->merge(['prioridad' => strtolower((string) $request->input('prioridad'))]);
        }

        $data = $request->validate([
            'asunto' => 'sometimes|string|max:200',
            'descripcion' => 'sometimes|nullable|string',
            'solicitante' => 'sometimes|nullable|string|max:150',
            'cargo' => 'sometimes|nullable|string|max:150',
            'categoria' => 'sometimes|in:preventivo,correctivo,instalacion,mejora,diagnostico,construccion,puesta_en_marcha',
            'fecha_asignacion' => 'sometimes|nullable|date',
            'fecha_vencimiento' => 'sometimes|nullable|date',
            'estatus' => 'sometimes|in:programado,en_proceso,realizado,vencido',
            'prioridad' => 'sometimes|in:alta,media,baja',
            'usuario_asignado_id' => 'sometimes|nullable|integer',
            'area_id' => 'sometimes|nullable|integer',
            'equipo_id' => 'sometimes|nullable|integer',
            'contrato_id' => 'sometimes|nullable|integer',
            'partida_numero' => 'sometimes|nullable|integer|min:1',
        ]);

        if (array_key_exists('usuario_asignado_id', $data)) {
            $nuevoAsignado = $this->resolveFk($request, 'usuario_asignado_id', Usuario::class);
            if ((int) ($servicio->usuario_asignado_id ?? 0) !== (int) ($nuevoAsignado ?? 0)) {
                if ($this->servicioEstaCerrado($servicio)) {
                    return response()->json([
                        'message' => 'No se puede reasignar un servicio programado que ya está realizado o cerrado.',
                    ], 422);
                }
            }
            $data['usuario_asignado_id'] = $nuevoAsignado;
            if ($nuevoAsignado !== null && Schema::hasColumn('servicios', 'categoria_especialidad')) {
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
        $targetContratoId = array_key_exists('contrato_id', $data) ? $data['contrato_id'] : $servicio->contrato_id;
        if ($targetContratoId && array_key_exists('partida_numero', $data) && $data['partida_numero'] !== null) {
            $contrato = Contrato::withoutGlobalScopes()->find($targetContratoId);
            if ($contrato && (int) $data['partida_numero'] > (int) $contrato->cantidad_partidas) {
                return response()->json(['message' => 'La partida seleccionada excede las partidas del contrato.'], 422);
            }
        }

        $asignadoPrevio = (int) ($servicio->usuario_asignado_id ?? 0);
        $estatusPrevio = strtolower((string) $servicio->estatus);
        $servicio->forceFill($data)->save();

        if ($servicio->usuario_asignado_id && (int) $servicio->usuario_asignado_id !== $asignadoPrevio) {
            $this->notificarAsignacion($servicio, (int) $servicio->usuario_asignado_id);
        }

        try {
            $estatusNuevo = strtolower((string) $servicio->estatus);
            if ($estatusPrevio !== 'realizado' && $estatusNuevo === 'realizado') {
                $bridge = base_path('ia_module/EventQueueBridge.php');
                if (is_file($bridge)) {
                    require_once $bridge;
                    $ultimoRep = $servicio->reportes()->latest('id')->first();
                    $notaCierre = $ultimoRep
                        ? trim((string) preg_replace('/\n?<!--CORE_META:[A-Za-z0-9+\/=]+-->\s*$/', '', (string) ($ultimoRep->desarrollo ?? '')))
                        : '';
                    \IaEventQueueBridge::enqueue((int) $servicio->dependencia_id, 'servicio_cerrado', (int) $servicio->id, [
                        'folio' => $servicio->folio,
                        'asunto' => $servicio->asunto,
                        'descripcion' => mb_substr((string) ($servicio->descripcion ?? ''), 0, 800),
                        'categoria' => $servicio->categoria,
                        'nota_cierre' => mb_substr($notaCierre, 0, 1200),
                        'area_id' => $servicio->area_id,
                        'equipo_id' => $servicio->equipo_id,
                        'usuario_asignado_id' => $servicio->usuario_asignado_id,
                        'minutos_trabajados' => $ultimoRep?->minutos_trabajados ?? null,
                    ]);
                }
            }
        } catch (\Throwable) {
            // Aislamiento total: el módulo IA nunca debe afectar el cierre de servicios
        }

        return response()->json($servicio->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']));
    }

    public function asignarContrato(Request $request, Servicio $servicio): JsonResponse
    {
        Contrato::ensureSchema();
        $this->authorize('update', $servicio);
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

        $servicio->forceFill([
            'contrato_id' => $contratoId,
            'partida_numero' => $partida,
        ])->save();

        return response()->json($servicio->load(['asignado', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id']));
    }

    public function destroy(Servicio $servicio): JsonResponse
    {
        $this->authorize('delete', $servicio);
        $servicio->delete();

        return response()->json(['message' => 'deleted']);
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

    private function notificarAsignacion(Servicio $servicio, int $usuarioId): void
    {
        try {
            $asignado = Usuario::whereKey($usuarioId)->first();
            \App\Models\Notificacion::create([
                'dependencia_id' => $servicio->dependencia_id,
                'tipo' => 'servicio_asignado',
                'referencia_tipo' => 'servicio',
                'referencia_id' => $servicio->id,
                'destinatario' => $asignado->email ?? '',
                'usuario_id' => $usuarioId,
                'titulo' => "Servicio {$servicio->folio} asignado",
                'asunto' => "Servicio {$servicio->folio} asignado",
                'cuerpo' => "Se te asignó el servicio {$servicio->folio}: {$servicio->asunto}",
                'estatus' => 'pendiente',
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
