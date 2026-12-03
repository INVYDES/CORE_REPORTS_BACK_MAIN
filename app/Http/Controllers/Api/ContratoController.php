<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContratoController extends Controller
{
    private function authUser(Request $request): Usuario
    {
        $user = $request->user() ?? auth()->user();
        if (! $user instanceof Usuario) {
            abort(401, 'No autenticado.');
        }

        return $user;
    }

    private function ensureOwnDependencia(Request $request, Contrato $contrato): void
    {
        if ((int) $contrato->dependencia_id !== (int) $this->authUser($request)->dependencia_id) {
            abort(403, 'El recurso no pertenece a tu dependencia.');
        }
    }

    private function resolveAreaId(Request $request, int $depId): ?int
    {
        $id = $request->input('area_id');
        if ($id === null || $id === '') {
            return null;
        }
        $area = Area::withoutGlobalScopes()
            ->where('dependencia_id', $depId)
            ->find((int) $id);

        return $area ? (int) $area->getKey() : null;
    }

    public function index(Request $request): JsonResponse
    {
        Contrato::ensureSchema();
        $this->authorize('viewAny', Contrato::class);

        $q = Contrato::with(['area:id,codigo,nombre'])
            ->withCount(['servicios', 'tickets']);

        if ($request->filled('estatus')) {
            $q->where('estatus', $request->string('estatus'));
        }
        if ($request->filled('tipo')) {
            $q->where('tipo', $request->string('tipo'));
        }
        if ($request->filled('area_id')) {
            $q->where('area_id', (int) $request->area_id);
        }
        if ($request->filled('search')) {
            $s = $request->string('search');
            $q->where(fn ($qq) => $qq
                ->where('numero', 'like', "%{$s}%")
                ->orWhere('descripcion', 'like', "%{$s}%"));
        }

        return response()->json(
            $q->orderByDesc('id')->paginate(min(max((int) $request->get('per_page', 50), 1), 100))
        );
    }

    public function store(Request $request): JsonResponse
    {
        Contrato::ensureSchema();
        $this->authorize('create', Contrato::class);

        $data = $request->validate([
            'tipo' => 'sometimes|in:contrato,oc,ot',
            'numero' => 'required|string|max:100',
            'descripcion' => 'nullable|string',
            'area_id' => 'nullable|integer',
            'cantidad_partidas' => 'required|integer|min:1|max:500',
            'estatus' => 'sometimes|in:activo,cerrado,cancelado',
        ]);

        $user = $this->authUser($request);
        $depId = (int) $user->dependencia_id;

        $contrato = new Contrato;
        $contrato->forceFill([
            'dependencia_id' => $depId,
            'area_id' => $this->resolveAreaId($request, $depId),
            'tipo' => $data['tipo'] ?? 'contrato',
            'numero' => trim((string) $data['numero']),
            'descripcion' => $data['descripcion'] ?? null,
            'cantidad_partidas' => (int) $data['cantidad_partidas'],
            'estatus' => $data['estatus'] ?? 'activo',
        ])->save();

        return response()->json(
            $contrato->load(['area:id,codigo,nombre'])->loadCount(['servicios', 'tickets']),
            201
        );
    }

    public function show(Request $request, Contrato $contrato): JsonResponse
    {
        Contrato::ensureSchema();
        $this->ensureOwnDependencia($request, $contrato);

        $contrato->load([
            'area:id,codigo,nombre',
            'servicios' => fn ($q) => $q
                ->with([
                    'asignado:id,nombre,apellidos',
                    'area:id,codigo,nombre',
                    'reportes' => fn ($rq) => $rq
                        ->with('creador:id,nombre,apellidos')
                        ->orderBy('fecha_inicio')
                        ->orderBy('id'),
                ])
                ->orderBy('partida_numero')
                ->orderByDesc('id'),
            'tickets' => fn ($q) => $q
                ->with([
                    'asignado:id,nombre,apellidos',
                    'area:id,codigo,nombre',
                    'reportes' => fn ($rq) => $rq
                        ->with('creador:id,nombre,apellidos')
                        ->orderBy('fecha_inicio')
                        ->orderBy('id'),
                ])
                ->orderBy('partida_numero')
                ->orderByDesc('id'),
        ]);

        $totalPartidas = max(1, (int) $contrato->cantidad_partidas);
        $partidas = [];
        for ($i = 1; $i <= $totalPartidas; $i++) {
            $servs = $contrato->servicios->where('partida_numero', $i)->values();
            $tkts = $contrato->tickets->where('partida_numero', $i)->values();
            $partidas[] = [
                'partida_numero' => $i,
                'servicios' => $servs,
                'tickets' => $tkts,
                'total_servicios' => $servs->count(),
                'total_tickets' => $tkts->count(),
                'total_reportes' => $servs->sum(fn ($s) => $s->reportes->count()) + $tkts->sum(fn ($t) => $t->reportes->count()),
            ];
        }

        $sinPartidaServicios = $contrato->servicios
            ->filter(fn ($s) => $s->partida_numero === null || $s->partida_numero < 1 || $s->partida_numero > $totalPartidas)
            ->values();
        $sinPartidaTickets = $contrato->tickets
            ->filter(fn ($t) => $t->partida_numero === null || $t->partida_numero < 1 || $t->partida_numero > $totalPartidas)
            ->values();

        if ($sinPartidaServicios->isNotEmpty() || $sinPartidaTickets->isNotEmpty()) {
            $partidas[] = [
                'partida_numero' => null,
                'servicios' => $sinPartidaServicios,
                'tickets' => $sinPartidaTickets,
                'total_servicios' => $sinPartidaServicios->count(),
                'total_tickets' => $sinPartidaTickets->count(),
                'total_reportes' => $sinPartidaServicios->sum(fn ($s) => $s->reportes->count()) + $sinPartidaTickets->sum(fn ($t) => $t->reportes->count()),
            ];
        }

        $payload = $contrato->toArray();
        $payload['partidas'] = $partidas;

        return response()->json($payload);
    }

    public function update(Request $request, Contrato $contrato): JsonResponse
    {
        Contrato::ensureSchema();
        $this->authorize('update', $contrato);

        $data = $request->validate([
            'tipo' => 'sometimes|in:contrato,oc,ot',
            'numero' => 'sometimes|string|max:100',
            'descripcion' => 'sometimes|nullable|string',
            'area_id' => 'sometimes|nullable|integer',
            'cantidad_partidas' => 'sometimes|integer|min:1|max:500',
            'estatus' => 'sometimes|in:activo,cerrado,cancelado',
        ]);

        if (array_key_exists('area_id', $data)) {
            $data['area_id'] = $this->resolveAreaId($request, (int) $contrato->dependencia_id);
        }
        if (isset($data['numero'])) {
            $data['numero'] = trim((string) $data['numero']);
        }

        $contrato->forceFill($data)->save();

        return response()->json(
            $contrato->load(['area:id,codigo,nombre'])->loadCount(['servicios', 'tickets'])
        );
    }

    public function destroy(Contrato $contrato): JsonResponse
    {
        Contrato::ensureSchema();
        $this->authorize('delete', $contrato);
        $contrato->delete();

        return response()->json(['message' => 'deleted']);
    }
}

