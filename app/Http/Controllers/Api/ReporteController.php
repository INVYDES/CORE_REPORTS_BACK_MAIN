<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ReportePdfMail;
use App\Models\Area;
use App\Models\Dependencia;
use App\Models\Equipo;
use App\Models\MaterialCatalogo;
use App\Models\Reporte;
use App\Models\Servicio;
use App\Models\Ticket;
use App\Models\Usuario;
use App\Services\CorreoAutomatizadoService;
use App\Services\InventarioService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ReporteController extends Controller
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

    /**
     * @return int[]
     */
    private function resolveUserIds(Request $request, string $field = 'ejecutores'): array
    {
        $ids = $request->input($field);
        if (! is_array($ids) || $ids === []) {
            return [];
        }

        $depId = $this->authUser($request)->dependencia_id;
        $solicitados = array_values(array_unique(array_map('intval', $ids)));

        $encontrados = Usuario::where('dependencia_id', $depId)
            ->whereIn('id', $solicitados)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($encontrados) !== count($solicitados)) {
            throw ValidationException::withMessages([
                'ejecutores' => 'Uno o más ejecutores no pertenecen a tu dependencia.',
            ]);
        }

        return $encontrados;
    }

    private function generarFolioSecuencial(int $dependenciaId): string
    {
        // Bloquea la fila de la empresa (dentro de la transacción del alta) para
        // que dos altas simultáneas no calculen el mismo consecutivo.
        \App\Models\Dependencia::withoutGlobalScopes()->whereKey($dependenciaId)->lockForUpdate()->first();

        $ahora = now('America/Mexico_City');
        $prefijo = 'REP-'.$ahora->format('ymd');
        $prefijoLegacy = 'REP-'.$ahora->format('Ymd');

        $ultimos = Reporte::withoutGlobalScopes()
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

    /**
     * Sincroniza directamente el estatus del Ticket o Servicio origen cuando se crea o edita un reporte,
     * sin depender de que ReporteObserver esté registrado en producción.
     */
    private function sincronizarOrigen(Reporte $reporte): void
    {
        try {
            $ahora = now('America/Mexico_City')->format('Y-m-d H:i:s');

            if ($reporte->ticket_id) {
                $ticket = Ticket::withoutGlobalScopes()->find((int) $reporte->ticket_id);
                if ($ticket) {
                    $yaCerrado = in_array(strtolower((string) $ticket->estatus), ['resuelto', 'cerrado'], true);
                    $fill = [
                        'fecha_atencion' => $ticket->fecha_atencion ?? $ahora,
                    ];
                    if ($reporte->estatus === 'finalizado') {
                        $fill['estatus'] = 'resuelto';
                        if (Schema::hasColumn('tickets', 'fecha_cierre')) {
                            $fill['fecha_cierre'] = $ticket->fecha_cierre ?? $ahora;
                        }
                    } elseif (in_array($reporte->estatus, ['abierto', 'parcial'], true) && $ticket->estatus === 'abierto') {
                        $fill['estatus'] = 'en_proceso';
                    }
                    $ticket->forceFill($fill)->save();

                    if ($reporte->estatus === 'finalizado' && ! $yaCerrado) {
                        try {
                            $bridge = base_path('ia_module/EventQueueBridge.php');
                            if (is_file($bridge)) {
                                require_once $bridge;
                                $notaLimpia = trim((string) preg_replace('/\n?<!--CORE_META:[A-Za-z0-9+\/=]+-->\s*$/', '', (string) ($reporte->desarrollo ?? '')));
                                \IaEventQueueBridge::enqueue((int) $ticket->dependencia_id, 'ticket_cerrado', (int) $ticket->id, [
                                    'folio' => $ticket->folio,
                                    'asunto' => $ticket->asunto,
                                    'descripcion' => mb_substr((string) ($ticket->descripcion ?? ''), 0, 800),
                                    'nota_cierre' => mb_substr($notaLimpia, 0, 1200),
                                    'area_id' => $reporte->area_id ?: $ticket->area_id,
                                    'equipo_id' => $reporte->equipo_id ?: $ticket->equipo_id,
                                    'usuario_asignado_id' => $ticket->usuario_asignado_id ?: $reporte->creado_por,
                                    'minutos_trabajados' => $reporte->minutos_trabajados ?? null,
                                ]);
                            }
                        } catch (\Throwable) {
                            // Aislamiento total del módulo IA
                        }
                    }
                }
            }

            if ($reporte->servicio_id) {
                $servicio = Servicio::withoutGlobalScopes()->find((int) $reporte->servicio_id);
                if ($servicio) {
                    $yaRealizado = strtolower((string) $servicio->estatus) === 'realizado';
                    if ($reporte->estatus === 'finalizado') {
                        $servicio->forceFill([
                            'estatus' => 'realizado',
                        ])->save();
                    } elseif (in_array($reporte->estatus, ['abierto', 'parcial'], true) && $servicio->estatus === 'programado') {
                        $servicio->forceFill([
                            'estatus' => 'en_proceso',
                        ])->save();
                    }

                    if ($reporte->estatus === 'finalizado' && ! $yaRealizado) {
                        try {
                            $bridge = base_path('ia_module/EventQueueBridge.php');
                            if (is_file($bridge)) {
                                require_once $bridge;
                                $notaLimpia = trim((string) preg_replace('/\n?<!--CORE_META:[A-Za-z0-9+\/=]+-->\s*$/', '', (string) ($reporte->desarrollo ?? '')));
                                \IaEventQueueBridge::enqueue((int) $servicio->dependencia_id, 'servicio_cerrado', (int) $servicio->id, [
                                    'folio' => $servicio->folio,
                                    'asunto' => $servicio->asunto,
                                    'descripcion' => mb_substr((string) ($servicio->descripcion ?? ''), 0, 800),
                                    'categoria' => $servicio->categoria,
                                    'nota_cierre' => mb_substr($notaLimpia, 0, 1200),
                                    'area_id' => $reporte->area_id ?: $servicio->area_id,
                                    'equipo_id' => $reporte->equipo_id ?: $servicio->equipo_id,
                                    'usuario_asignado_id' => $servicio->usuario_asignado_id ?: $reporte->creado_por,
                                    'minutos_trabajados' => $reporte->minutos_trabajados ?? null,
                                ]);
                            }
                        } catch (\Throwable) {
                            // Aislamiento total del módulo IA
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Error en sincronizarOrigen: ' . $e->getMessage());
        }
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user() ?? auth()->user();
        if ($user && isset($user->dependencia_id) && (int) $request->get('page', 1) <= 1) {
            try {
                DB::table('reportes')
                    ->where('dependencia_id', (int) $user->dependencia_id)
                    ->where('folio', 'like', 'REP-20%')
                    ->update([
                        'folio' => DB::raw("CONCAT('REP-', SUBSTRING(folio, 7))"),
                    ]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $perPage = min(max((int) $request->get('per_page', 15), 1), 100);

        // ligero=1: solo los campos para cruzar reportes con tickets/servicios,
        // sin relaciones. Las listas lo usan para saber qué origen está resuelto.
        if ($request->boolean('ligero')) {
            return response()->json(
                $this->filteredQuery($request)
                    ->select(['id', 'folio', 'tipo', 'ticket_id', 'servicio_id', 'estatus', 'fecha_inicio'])
                    ->orderByDesc('fecha_inicio')->orderByDesc('id')
                    ->paginate($perPage)
            );
        }

        $q = $this->filteredQuery($request)
            ->with(['creador', 'responsable', 'ticket', 'servicio', 'ejecutores.usuario', 'materiales.material']);

        return response()->json($q->orderByDesc('fecha_inicio')->orderByDesc('id')->paginate($perPage));
    }

    public function export(Request $request): Response
    {
        $request->validate(['formato' => 'nullable|in:csv,xlsx']);

        $formato = (string) $request->get('formato', 'csv');
        $query = $this->filteredQuery($request)
            ->with(['creador', 'responsable', 'ticket', 'servicio', 'area', 'equipo', 'ejecutores.usuario', 'materiales.material', 'evidencias'])
            ->orderByDesc('fecha_inicio');

        $headers = [
            'Folio', 'Tipo', 'Origen', 'Categoria', 'Estatus', 'Fecha inicio', 'Fecha fin',
            'Area', 'Equipo', 'Responsable', 'Creado por', 'Ejecutores', 'Desarrollo',
            'Mano de obra', 'Materiales', 'Costo materiales', 'Total', 'Evidencias',
            'URL evidencias', 'Conformidad', 'Firmado por',
        ];

        $rows = (function () use ($query) {
            foreach ($query->lazy(500) as $reporte) {
                yield $this->exportRow($reporte);
            }
        })();

        $sufijo = now()->format('Ymd-His');

        if ($formato === 'xlsx' && class_exists(\App\Support\XlsxWriter::class)) {
            return response()->streamDownload(function () use ($headers, $rows): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                \App\Support\XlsxWriter::stream($out, 'Reportes', $headers, $rows);
                fclose($out);
            }, 'reportes-'.$sufijo.'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, no-cache',
            ]);
        }

        return response()->streamDownload(function () use ($headers, $rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ',', '"', '\\');

            foreach ($rows as $row) {
                fputcsv($out, array_map([$this, 'safeCsvCell'], $row), ',', '"', '\\');
            }

            fclose($out);
        }, 'reportes-'.$sufijo.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    private function exportRow(Reporte $r): array
    {
        $evidencias = $r->evidencias;
        $cleanDesarrollo = preg_replace('/\n?<!--CORE_META:[A-Za-z0-9+\/=]+-->\s*$/', '', (string) ($r->desarrollo ?? ''));

        return [
            $r->folio,
            $r->tipo,
            $r->ticket?->folio ?: ($r->servicio?->folio ?: ''),
            $r->categoria,
            $r->estatus,
            $r->fecha_inicio?->format('Y-m-d H:i') ?? '',
            $r->fecha_fin?->format('Y-m-d H:i') ?? '',
            $r->area?->nombre ?: '',
            $r->equipo?->nombre ?: '',
            $r->responsable ? trim($r->responsable->nombre.' '.$r->responsable->apellidos) : '',
            $r->creador ? trim($r->creador->nombre.' '.$r->creador->apellidos) : '',
            $r->ejecutores->map(fn ($e) => $e->usuario ? trim($e->usuario->nombre.' '.$e->usuario->apellidos) : null)->filter()->implode(', '),
            $cleanDesarrollo,
            (float) $r->costo_mano_obra,
            $r->materiales->count(),
            (float) $r->costo_materiales,
            (float) $r->costo_mano_obra + (float) $r->costo_materiales,
            $evidencias->count(),
            $evidencias->map(fn ($e) => $e->url)->filter()->implode(' '),
            $r->conformidad_estatus ?? '',
            $r->conformidad_firmado_por ?? '',
        ];
    }

    /** @return Builder<Reporte> */
    private function filteredQuery(Request $request): Builder
    {
        $q = Reporte::query();

        $user = $request->user() ?? auth()->user();
        if ($user && in_array((int) $user->rol, Usuario::ROLES_OPERATIVOS, true)) {
            $q->where('creado_por', $user->id);
        } elseif ($request->filled('creado_por')) {
            $q->where('creado_por', (int) $request->get('creado_por'));
        }

        if ($request->filled('tipo')) {
            $q->where('tipo', $request->string('tipo'));
        }
        if ($request->filled('estatus')) {
            $q->where('estatus', $request->string('estatus'));
        }
        if ($request->filled('categoria')) {
            $q->where('categoria', $request->string('categoria'));
        }
        if ($request->filled('area_id')) {
            $q->where('area_id', (int) $request->get('area_id'));
        }
        if ($request->filled('equipo_id')) {
            $q->where('equipo_id', (int) $request->get('equipo_id'));
        }
        if ($request->filled('desde') || $request->filled('hasta')) {
            $q->whereBetween('fecha_inicio', [
                $request->date('desde')?->startOfDay() ?? now()->subYear()->startOfDay(),
                $request->date('hasta')?->endOfDay() ?? now()->endOfDay(),
            ]);
        }
        if ($request->filled('search')) {
            $s = $request->string('search');
            $q->where(fn ($qq) => $qq
                ->where('folio', 'like', "%{$s}%")
                ->orWhere('desarrollo', 'like', "%{$s}%"));
        }

        return $q;
    }

    private function safeCsvCell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;

        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }

    public function store(Request $request, InventarioService $inv): JsonResponse
    {
        try {
            $this->authorize('create', Reporte::class);

        Reporte::ensureSchema();
        $data = $request->validate([
            'folio' => ['sometimes', 'nullable', 'string', 'max:50', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]*$~'],
            'tipo' => 'required|in:ticket,servicio,libre',
            'ticket_id' => 'nullable|integer',
            'servicio_id' => 'nullable|integer',
            'categoria' => 'nullable|in:preventivo,correctivo,diagnostico,instalacion,mejora,construccion,puesta_en_marcha',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'required|date|after:fecha_inicio',
            'desarrollo' => 'nullable|string',
            'estatus' => 'sometimes|in:abierto,parcial,finalizado,descartado',
            'area_id' => 'nullable|integer',
            'equipo_id' => 'nullable|integer',
            'responsable_id' => 'nullable|integer',
            'hora_salida' => 'nullable|date',
            'hora_llegada' => 'nullable|date',
            'hora_inicio_diagnostico' => 'nullable|date',
            'hora_inicio_trabajo' => 'nullable|date',
            'hora_fin_trabajo' => 'nullable|date',
            'hora_regreso' => 'nullable|date',
            'es_retrabajo' => 'sometimes|boolean',
            'reporte_origen_id' => 'nullable|integer',
            'costo_mano_obra' => 'sometimes|numeric|min:0',
            'costo_materiales' => 'sometimes|numeric|min:0',
            'ejecutores' => 'sometimes|array',
            'ejecutores.*' => 'integer',
            'materiales' => 'sometimes|array',
            'materiales.*.material_id' => 'required_with:materiales|integer',
            'materiales.*.cantidad' => 'required_with:materiales|numeric|min:0.01',
            'evidencias' => 'sometimes|array|max:20',
            'evidencias.*' => 'file|mimes:jpg,jpeg,png,gif,webp,pdf,csv,xls,xlsx|max:10240',
            'evidenciaFotografica' => [
                'sometimes',
                'array',
                'max:20',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    foreach ((array) $value as $item) {
                        $url = is_array($item) ? ($item['url'] ?? null) : $item;
                        $url = is_string($url) ? trim($url) : '';

                        if ($url === '') {
                            $fail('La evidencia fotográfica no es válida.');

                            return;
                        }

                        if (preg_match('/^data:/i', $url)) {
                            if (! preg_match('#^data:image/(jpeg|jpg|png|gif|webp);base64,[A-Za-z0-9+/=\s]+$#i', $url)) {
                                $fail('La evidencia debe ser una imagen válida (JPEG, PNG, GIF o WEBP).');
                            }

                            continue;
                        }

                        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                        // FILTER_VALIDATE_URL acepta comillas y < >: se rechazan para que la
                        // URL no pueda romper atributos HTML al mostrarse o imprimirse.
                        if (! filter_var($url, FILTER_VALIDATE_URL)
                            || ! in_array($scheme, ['http', 'https'], true)
                            || preg_match('/[\x00-\x20"\'<>\x5c`]/', $url)) {
                            $fail('La evidencia debe ser una URL válida o una imagen en base64.');

                            return;
                        }
                    }
                },
            ],
        ]);

        $user = $this->authUser($request);
        if ((int) $user->rol === Usuario::ROLE_INGENIERO_SOPORTE && ($data['tipo'] ?? '') === 'ticket') {
            return response()->json([
                'message' => 'Un Ingeniero de Soporte no atiende tickets; solo puede reportar servicios programados o reportes libres.',
            ], 403);
        }
        $dep = $user->dependencia;
        if ($dep) {
            $countMes = Reporte::whereYear('fecha_inicio', now()->year)
                ->whereMonth('fecha_inicio', now()->month)
                ->count();
            if ($countMes >= $dep->limite_reportes_mensuales) {
                return response()->json(['message' => 'Límite de reportes mensuales alcanzado'], 422);
            }
        }

        $data['ticket_id'] = $this->resolveFk($request, 'ticket_id', Ticket::class);
        $data['servicio_id'] = $this->resolveFk($request, 'servicio_id', Servicio::class);
        $data['area_id'] = $this->resolveFk($request, 'area_id', Area::class);
        $data['equipo_id'] = $this->resolveFk($request, 'equipo_id', Equipo::class);
        $data['responsable_id'] = $this->resolveFk($request, 'responsable_id', Usuario::class);
        $data['reporte_origen_id'] = $this->resolveFk($request, 'reporte_origen_id', Reporte::class);

        // Reportes libres de seguimiento: siempre se enlazan a la raíz de la cadena.
        if ($data['reporte_origen_id'] !== null) {
            $origenRep = Reporte::find($data['reporte_origen_id']);
            if ($origenRep) {
                $data['reporte_origen_id'] = (int) ($origenRep->reporte_origen_id ?: $origenRep->id);
                $trz = $this->trazabilidad($origenRep);
                if ($trz['cerrada'] && ($data['tipo'] ?? '') === 'libre') {
                    return response()->json(['message' => 'La incidencia ya fue cerrada; no se pueden agregar más reportes de seguimiento.'], 422);
                }
            }
        }

        $ejecutores = $this->resolveUserIds($request, 'ejecutores');
        if (empty($ejecutores) && $user) {
            $ejecutores = [(int) $user->id];
        }
        unset($data['ejecutores'], $data['materiales'], $data['evidencias'], $data['evidenciaFotografica']);

        if ($data['tipo'] === 'libre') {
            $data['ticket_id'] = null;
            $data['servicio_id'] = null;
        } elseif ($data['tipo'] === 'ticket') {
            $data['servicio_id'] = null;
            if ($data['ticket_id'] === null) {
                return response()->json(['message' => 'Un reporte de tipo ticket requiere ticket_id'], 422);
            }
        } elseif ($data['tipo'] === 'servicio') {
            $data['ticket_id'] = null;
            if ($data['servicio_id'] === null) {
                return response()->json(['message' => 'Un reporte de tipo servicio requiere servicio_id'], 422);
            }
        }

        if ($data['tipo'] === 'ticket' && Ticket::whereKey($data['ticket_id'])->whereIn('estatus', ['resuelto', 'cerrado'])->exists()) {
            return response()->json(['message' => 'El ticket ya está cerrado; no se pueden agregar más reportes.'], 422);
        }
        if ($data['tipo'] === 'servicio' && Servicio::whereKey($data['servicio_id'])->whereIn('estatus', ['realizado', 'finalizado', 'completado', 'cerrado'])->exists()) {
            return response()->json(['message' => 'El servicio ya fue realizado; no se pueden agregar más reportes.'], 422);
        }

        $depId = (int) $user->dependencia_id;
        $materiales = collect((array) $request->input('materiales', []))
            ->map(function ($m) use ($depId) {
                $materialId = (int) ($m['material_id'] ?? 0);
                $material = MaterialCatalogo::where('dependencia_id', $depId)->find($materialId);

                if ($material === null) {
                    throw ValidationException::withMessages([
                        'materiales' => "El material {$materialId} no pertenece a tu dependencia.",
                    ]);
                }

                return [
                    'material' => $material,
                    'cantidad' => (float) ($m['cantidad'] ?? 1),
                ];
            })
            ->values();

        $archivos = (array) $request->file('evidencias', []);
        $totalEvidencias = count($archivos) + count((array) $request->input('evidenciaFotografica', []));
        if ($totalEvidencias > 20) {
            throw ValidationException::withMessages([
                'evidencias' => 'Puedes adjuntar como maximo 20 archivos por reporte.',
            ]);
        }

        $hasRutaColumn = Schema::hasColumn('reporte_evidencias', 'ruta');

        $reporte = DB::transaction(function () use ($request, $user, $data, $ejecutores, $materiales, $inv, $hasRutaColumn) {
            $depId = (int) $user->dependencia_id;
            $data['dependencia_id'] = $depId;
            $data['creado_por'] = $user->id;

            $folioActual = trim((string) ($data['folio'] ?? ''));
            if ($folioActual === '' || preg_match('/^REP-\d{6}$/', $folioActual)) {
                $data['folio'] = $this->generarFolioSecuencial($depId);
            }
            $data['estatus'] = $data['estatus'] ?? 'abierto';

            // Registro interno de la categoría de especialidad del técnico/incidencia
            if (Schema::hasColumn('reportes', 'categoria_especialidad') && empty($data['categoria_especialidad'])) {
                $catEsp = null;
                if (! empty($data['ticket_id']) && Schema::hasColumn('tickets', 'categoria_especialidad')) {
                    $catEsp = Ticket::withoutGlobalScopes()->whereKey((int) $data['ticket_id'])->value('categoria_especialidad');
                }
                if (empty($catEsp) && ! empty($data['servicio_id']) && Schema::hasColumn('servicios', 'categoria_especialidad')) {
                    $catEsp = Servicio::withoutGlobalScopes()->whereKey((int) $data['servicio_id'])->value('categoria_especialidad');
                }
                if (empty($catEsp) && Schema::hasColumn('usuarios', 'categoria_especialidad')) {
                    $primerEjecutorId = ! empty($ejecutores) ? (int) $ejecutores[0] : (int) $user->id;
                    $catEsp = Usuario::withTrashed()->whereKey($primerEjecutorId)->value('categoria_especialidad')
                        ?: ($user->categoria_especialidad ?? null);
                }
                if (! empty($catEsp)) {
                    $data['categoria_especialidad'] = trim((string) $catEsp);
                }
            }

            $reporte = new Reporte;
            $reporte->forceFill($data);
            $reporte->save();

            foreach ($ejecutores as $uid) {
                $reporte->ejecutores()->create([
                    'dependencia_id' => $reporte->dependencia_id,
                    'usuario_id' => $uid,
                ]);
            }

            foreach ($materiales as $m) {
                $reporte->materiales()->create([
                    'dependencia_id' => $reporte->dependencia_id,
                    'material_id' => $m['material']->id,
                    'cantidad' => $m['cantidad'],
                    'costo_unitario' => $m['material']->costo_unitario,
                ]);
                $inv->registrarSalida(
                    $reporte->dependencia_id,
                    $m['material']->id,
                    $m['cantidad'],
                    'reporte',
                    $reporte->id,
                    $user->id
                );
            }

            $carpetaEvidencias = 'evidencias/'.$reporte->dependencia_id;
            $optimizer = app(\App\Services\ImageOptimizationService::class);

            if ($request->hasFile('evidencias')) {
                foreach ($request->file('evidencias') as $file) {
                    $mime = $file->getMimeType() ?: 'application/octet-stream';
                    $isImage = str_starts_with($mime, 'image/');
                    $carpeta = $carpetaEvidencias.'/'.($isImage ? 'imagenes' : 'documentos');
                    $pesoKb = (int) ceil($file->getSize() / 1024);

                    if ($isImage) {
                        $opt = $optimizer->optimizeToJpeg((string) $file->get());
                        if ($opt['optimized']) {
                            $path = $carpeta.'/'.uniqid('ev_', true).'.jpg';
                            Storage::disk('public')->put($path, $opt['bytes']);
                            $mime = 'image/jpeg';
                            $pesoKb = (int) ceil(strlen($opt['bytes']) / 1024);
                        } else {
                            $path = $file->store($carpeta, 'public');
                        }
                    } else {
                        $path = $file->store($carpeta, 'public');
                    }

                    $url = Storage::disk('public')->url($path);

                    $evPayload = [
                        'dependencia_id' => $reporte->dependencia_id,
                        'url' => $url,
                        'tipo_archivo' => $mime,
                        'peso_kb' => $pesoKb,
                        'subido_por' => $user->id,
                    ];
                    if ($hasRutaColumn) {
                        $evPayload['ruta'] = $path;
                        $evPayload['disco'] = 'public';
                    }
                    $reporte->evidencias()->create($evPayload);
                }
            }

            $evidenciasInput = $request->input('evidenciaFotografica');
            if (is_array($evidenciasInput)) {
                foreach ($evidenciasInput as $evi) {
                    $valor = is_string($evi) ? $evi : ($evi['url'] ?? null);
                    $valor = is_string($valor) ? trim($valor) : null;

                    if ($valor === null || $valor === '') {
                        continue;
                    }

                    $ruta = null;
                    if (preg_match('#^data:image/(jpeg|jpg|png|gif|webp);base64,(.+)$#is', $valor, $m)) {
                        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
                        $mime = 'image/'.($ext === 'jpg' ? 'jpeg' : $ext);
                        $bytes = base64_decode($m[2], true);
                        if ($bytes === false) {
                            continue;
                        }
                        $opt = $optimizer->optimizeToJpeg($bytes);
                        if ($opt['optimized']) {
                            $bytes = $opt['bytes'];
                            $ext = 'jpg';
                            $mime = 'image/jpeg';
                        }
                        $filename = $carpetaEvidencias.'/imagenes/'.uniqid('ev_', true).'.'.$ext;
                        Storage::disk('public')->put($filename, $bytes);
                        $ruta = $filename;
                        $url = Storage::disk('public')->url($filename);
                        $pesoKb = (int) ceil(strlen($bytes) / 1024);
                    } else {
                        $url = $valor;
                        $mime = is_array($evi) ? ($evi['tipoArchivo'] ?? $evi['tipo_archivo'] ?? null) : null;
                        $pesoKb = 0;
                    }

                    $evPayload = [
                        'dependencia_id' => $reporte->dependencia_id,
                        'url' => $url,
                        'tipo_archivo' => $mime,
                        'peso_kb' => $pesoKb,
                        'subido_por' => $user->id,
                    ];
                    if ($hasRutaColumn && $ruta) {
                        $evPayload['ruta'] = $ruta;
                        $evPayload['disco'] = 'public';
                    }
                    $reporte->evidencias()->create($evPayload);
                }
            }

            $this->sincronizarOrigen($reporte);

            return $reporte;
        });

        // Enviar reporte por correo si fue solicitado
        $destinatarios = array_values(array_filter(
            array_map('trim', (array) $request->input('destinatarios_correo', [])),
            fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)
        ));

        $correoEnviado = false;
        $correoError = null;
        if ($request->boolean('enviar_correo') && !empty($destinatarios)) {
            $empresaReporte = $reporte->dependencia ?? Dependencia::withoutGlobalScopes()->find($reporte->dependencia_id);
            if ($empresaReporte && $empresaReporte->tieneSmtpConfigurado()) {
                try {
                    $pdfContent = $this->renderPdfObject($reporte)->output();
                    $comentario = $request->input('comentario_correo');
                    $mailerEmpresa = $empresaReporte->configurarMailerDinamico();
                    Mail::mailer($mailerEmpresa)->to($destinatarios)->send(new ReportePdfMail($reporte, $pdfContent, $comentario));
                    $correoEnviado = true;
                } catch (\Throwable $e) {
                    Log::error('Error al enviar correo del reporte (SMTP empresa): ' . $e->getMessage(), [
                        'reporte_id' => $reporte->id,
                        'destinatarios' => $destinatarios,
                    ]);
                    $correoError = $e->getMessage();
                }
            } elseif (app()->runningUnitTests() && app(CorreoAutomatizadoService::class)->habilitado('reporte')) {
                try {
                    $pdfContent = $this->renderPdfObject($reporte)->output();
                    $comentario = $request->input('comentario_correo');
                    Mail::to($destinatarios)->send(new ReportePdfMail($reporte, $pdfContent, $comentario));
                    $correoEnviado = true;
                } catch (\Throwable $e) {
                    $correoError = $e->getMessage();
                }
            } else {
                $correoError = 'Para enviar reportes por correo, primero configura y activa el correo saliente (SMTP) de tu empresa en la sección Mi Perfil.';
            }
        }

        $resData = $reporte->load(['ejecutores', 'materiales', 'evidencias'])->toArray();
        $resData['correo_enviado'] = $correoEnviado;
        $resData['correo_error'] = $correoError;

        return response()->json($resData, 201);
    } catch (\Illuminate\Validation\ValidationException $ve) {
        throw $ve;
    } catch (\Illuminate\Auth\Access\AuthorizationException $ae) {
        return response()->json([
            'success' => false,
            'message' => 'No tienes permisos para crear reportes.',
        ], 403);
    } catch (\Throwable $e) {
        Log::error('Error al guardar reporte: ' . $e->getMessage(), [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        return response()->json([
            'success' => false,
            'message' => 'Error al guardar reporte. Intenta de nuevo.',
        ], 500);
    }
}

    /**
     * Cadena de reportes relacionados (mismo ticket, mismo servicio o misma cadena libre),
     * en orden cronológico, y si la incidencia ya fue cerrada.
     *
     * @return array{reportes: array<int, array<string, mixed>>, cerrada: bool, secuencia: int}
     */
    private function trazabilidad(Reporte $reporte): array
    {
        $q = Reporte::query();
        if ($reporte->ticket_id) {
            $q->where('ticket_id', $reporte->ticket_id);
        } elseif ($reporte->servicio_id) {
            $q->where('servicio_id', $reporte->servicio_id);
        } else {
            $raiz = $reporte->reporte_origen_id ?: $reporte->id;
            $q->where(fn ($qq) => $qq->where('id', $raiz)->orWhere('reporte_origen_id', $raiz));
        }

        $cadena = $q->with('creador:id,nombre,apellidos')
            ->orderBy('fecha_inicio')->orderBy('id')->get();

        $secuencia = 0;
        $lista = [];
        foreach ($cadena as $i => $r) {
            if ($r->id === $reporte->id) {
                $secuencia = $i + 1;
            }
            $lista[] = [
                'secuencia' => $i + 1,
                'id' => $r->id,
                'folio' => $r->folio,
                'estatus' => $r->estatus,
                'categoria' => $r->categoria,
                'fecha_inicio' => $r->fecha_inicio,
                'fecha_fin' => $r->fecha_fin,
                'creador' => $r->creador ? trim($r->creador->nombre.' '.($r->creador->apellidos ?? '')) : null,
            ];
        }

        $cerrada = $cadena->contains(fn ($r) => $r->estatus === 'finalizado');
        if ($reporte->ticket_id && $reporte->ticket) {
            $cerrada = $cerrada || in_array(strtolower((string) $reporte->ticket->estatus), ['resuelto', 'cerrado'], true);
        }
        if ($reporte->servicio_id && $reporte->servicio) {
            $cerrada = $cerrada || in_array(strtolower((string) $reporte->servicio->estatus), ['realizado', 'finalizado', 'completado', 'cerrado'], true);
        }

        return ['reportes' => $lista, 'cerrada' => $cerrada, 'secuencia' => $secuencia];
    }

    public function show(Request $request, Reporte $reporte): JsonResponse
    {
        try {
            \App\Models\Contrato::ensureSchema();
            $this->ensureOwnDependencia($request, $reporte);

            $relations = ['creador', 'responsable', 'ticket', 'servicio', 'area', 'equipo', 'contrato:id,tipo,numero,cantidad_partidas,area_id', 'ejecutores.usuario', 'materiales.material', 'evidencias'];
            if (method_exists($reporte, 'origen')) {
                $relations[] = 'origen';
            }
            $reporte->loadMissing($relations);

            $payload = $reporte->toArray();
            $trazabilidad = $this->trazabilidad($reporte);
            $payload['reportes_relacionados'] = $trazabilidad['reportes'];
            $payload['incidencia_cerrada'] = $trazabilidad['cerrada'];
            $payload['secuencia'] = $trazabilidad['secuencia'];

            return response()->json($payload);
        } catch (\Throwable $e) {
            Log::error('Error en ReporteController::show: ' . $e->getMessage(), [
                'exception' => $e,
                'reporte_id' => $reporte->id ?? null,
            ]);

            return response()->json([
                'message' => 'Error al cargar reporte. Intenta de nuevo.',
            ], 500);
        }
    }

    public function update(Request $request, Reporte $reporte): JsonResponse
    {
        // Los reportes emitidos son inmutables: el seguimiento se hace con nuevos reportes.
        return response()->json([
            'message' => 'Los reportes emitidos no se pueden editar. Si el trabajo fue parcial, genera un nuevo reporte de seguimiento hasta cerrar la incidencia.',
        ], 403);
    }

    public function asignarContrato(Request $request, Reporte $reporte): JsonResponse
    {
        \App\Models\Contrato::ensureSchema();
        $this->ensureOwnDependencia($request, $reporte);
        $user = $this->authUser($request);
        if (! in_array((int) $user->rol, [1, 4], true)) {
            return response()->json(['message' => 'Solo administradores pueden asignar contrato, OC u OT.'], 403);
        }

        $data = $request->validate([
            'contrato_id' => 'nullable|integer',
            'partida_numero' => 'nullable|integer|min:1',
        ]);

        $contratoId = $this->resolveFk($request, 'contrato_id', \App\Models\Contrato::class);
        $partida = $contratoId ? (int) ($data['partida_numero'] ?? 1) : null;

        if ($contratoId !== null) {
            $contrato = \App\Models\Contrato::withoutGlobalScopes()->find($contratoId);
            if ($contrato && $partida > (int) $contrato->cantidad_partidas) {
                return response()->json(['message' => 'La partida seleccionada excede las partidas del contrato.'], 422);
            }
        }

        $reporte->forceFill([
            'contrato_id' => $contratoId,
            'partida_numero' => $partida,
        ])->save();

        if ($reporte->ticket_id) {
            Ticket::withoutGlobalScopes()->whereKey((int) $reporte->ticket_id)->update([
                'contrato_id' => $contratoId,
                'partida_numero' => $partida,
            ]);
        }
        if ($reporte->servicio_id) {
            Servicio::withoutGlobalScopes()->whereKey((int) $reporte->servicio_id)->update([
                'contrato_id' => $contratoId,
                'partida_numero' => $partida,
            ]);
        }

        return response()->json($reporte->load(['contrato:id,tipo,numero,cantidad_partidas,area_id']));
    }

    public function destroy(Request $request, Reporte $reporte, InventarioService $inv): JsonResponse
    {
        $this->authorize('delete', $reporte);
        $user = $this->authUser($request);

        DB::transaction(function () use ($user, $reporte, $inv): void {
            foreach ($reporte->materiales()->get() as $item) {
                try {
                    $inv->revertirSalida(
                        $reporte->dependencia_id,
                        (int) $item->material_id,
                        (float) $item->cantidad,
                        $reporte->id,
                        $user->id,
                        'Devolución por eliminación del reporte '.$reporte->folio
                    );
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            $reporte->delete();
        });

        return response()->json(['message' => 'deleted']);
    }

    public function conformidad(Request $request, Reporte $reporte): JsonResponse
    {
        $this->authorize('conformidad', $reporte);

        $data = $request->validate([
            'conformidad_estatus' => 'required|in:aprobado,rechazado',
            'conformidad_firmado_por' => 'required|string|max:150',
            'ftfr' => 'sometimes|boolean',
        ]);

        $reporte->update([
            'conformidad_estatus' => $data['conformidad_estatus'],
            'conformidad_firmado_por' => $data['conformidad_firmado_por'],
            'conformidad_fecha' => now(),
            'ftfr' => $data['ftfr'] ?? $reporte->ftfr,
        ]);

        return response()->json($reporte);
    }

    private function resolveInlineImage(?string $path, ?string $disk = null): ?string
    {
        $path = trim((string) ($path ?? ''));
        if ($path === '' || \Illuminate\Support\Str::startsWith($path, 'data:')) {
            return \Illuminate\Support\Str::startsWith($path, 'data:image') ? $path : null;
        }

        $uploads = app(\App\Services\UploadStorageService::class);
        if (method_exists($uploads, 'inlineImage')) {
            try {
                $res = $uploads->inlineImage($path, $disk);
                if ($res) return $res;
            } catch (\Throwable) {
                // continuar al fallback directo
            }
        }

        // Fallback directo leyendo el archivo de almacenamiento
        try {
            $cleanPath = ltrim($path, '/');
            if (\Illuminate\Support\Str::startsWith($cleanPath, 'storage/')) {
                $cleanPath = substr($cleanPath, strlen('storage/'));
            }
            $diskName = $disk ?: (method_exists($uploads, 'diskName') ? $uploads->diskName() : 'public');
            if (Storage::disk($diskName)->exists($cleanPath)) {
                $bytes = Storage::disk($diskName)->get($cleanPath);
                if (is_string($bytes) && $bytes !== '') {
                    $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'image/jpeg';
                    return 'data:'.$mime.';base64,'.base64_encode($bytes);
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    public function renderPdfObject(Reporte $reporte): mixed
    {
        $reporte->loadMissing(['creador', 'responsable', 'ticket', 'servicio', 'area', 'equipo', 'ejecutores.usuario', 'materiales.material', 'evidencias', 'dependencia']);
        $rawDesarrollo = (string) ($reporte->desarrollo ?? '');
        $meta = [];
        if (preg_match('/<!--CORE_META:([\s\S]*?)-->\s*$/', $rawDesarrollo, $m)) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }
        $cleanDesarrollo = trim((string) preg_replace('/\n*<!--CORE_META:([\s\S]*?)-->\s*$/', '', $rawDesarrollo));
        $empresa = $reporte->dependencia;

        $logoSrc = null;
        if ($empresa?->logo_ruta) {
            $logoSrc = $this->resolveInlineImage($empresa->logo_ruta, $empresa->logo_disco);
        } elseif ($empresa?->logo) {
            $logoSrc = $this->resolveInlineImage($empresa->logo);
        }

        $e = fn ($val) => htmlspecialchars((string) ($val ?? ''), ENT_QUOTES, 'UTF-8');
        $empresaNombre = $e($empresa?->nombre ?? 'CoreReports');
        $folio = $e(preg_replace('/^(TKT|REP|SRV)-20(\d{2}\d*-)/i', '$1-$2', (string) $reporte->folio));
        $creador = $e($reporte->creador ? trim($reporte->creador->nombre.' '.$reporte->creador->apellidos) : '—');
        $puesto = $e($meta['cargo'] ?? ($reporte->creador?->puesto ?? 'Especialista Técnico'));
        $numEmpleado = $e($reporte->creador?->numero_empleado ?? str_pad((string) ($reporte->creador?->id ?? '001'), 3, '0', STR_PAD_LEFT));
        $correo = $e($reporte->creador?->email ?? $empresa?->email ?? '—');
        $fecha = $reporte->fecha_inicio ? $reporte->fecha_inicio->format('Y-m-d') : ($reporte->created_at ? $reporte->created_at->format('Y-m-d') : '—');

        $origenFolioClean = preg_replace('/^(Ticket|Servicio):\s*/i', '', (string) ($reporte->ticket?->folio ?? $reporte->servicio?->folio ?? '0000'));
        $origenFolio = $e(preg_replace('/^(TKT|REP|SRV)-20(\d{2}\d*-)/i', '$1-$2', (string) $origenFolioClean));
        $areaNombre = $e($meta['areaTexto'] ?? ($reporte->area?->nombre ?? 'Área General'));
        $responsableArea = $e($meta['responsable'] ?? ($reporte->responsable ? trim($reporte->responsable->nombre.' '.$reporte->responsable->apellidos) : '—'));

        $catMap = [
            'preventivo' => 'MANTENIMIENTO PREVENTIVO',
            'correctivo' => 'MANTENIMIENTO CORRECTIVO',
            'instalacion' => 'INSTALACIÓN',
            'mejora' => 'MEJORA',
            'diagnostico' => 'DIAGNÓSTICO',
            'construccion' => 'CONSTRUCCIÓN',
            'puesta_en_marcha' => 'PUESTA EN MARCHA',
        ];
        $rawCat = trim((string) ($reporte->categoria ?? ''));
        $categoriaUpper = $rawCat !== ''
            ? ($catMap[mb_strtolower($rawCat)] ?? mb_strtoupper($rawCat))
            : '';
        $subtituloReporte = $categoriaUpper !== ''
            ? 'REPORTE DE SERVICIO / ' . $e($categoriaUpper)
            : 'REPORTE DE SERVICIO';
        $fallaRaw = $meta['falla'] ?? $meta['fallaLibre'] ?? ($reporte->ticket?->asunto ?? 'Sin falla reportada.');
        $conclusionRaw = $meta['conclusion'] ?? ($reporte->estatus === 'finalizado' ? 'Trabajo finalizado satisfactoriamente.' : 'Trabajo en proceso, pendiente de finalización.');

        $formatParagraphs = function ($text, $fallback = 'Sin información.') use ($e) {
            $raw = trim((string) $text);
            if ($raw === '') return '<p style="margin:0 0 10px 0;line-height:1.6;text-align:justify;color:#1e293b;font-size:9.5pt;">'.$fallback.'</p>';
            $lines = preg_split('/\r?\n+/', $raw);
            $lines = array_filter(array_map('trim', $lines));
            if (empty($lines)) return '<p style="margin:0 0 10px 0;line-height:1.6;text-align:justify;color:#1e293b;font-size:9.5pt;">'.$fallback.'</p>';
            $out = '';
            foreach ($lines as $line) {
                $out .= '<p style="margin:0 0 12px 0;line-height:1.6;text-align:justify;color:#1e293b;font-size:9.5pt;">'.$e($line).'</p>';
            }
            return $out;
        };

        $fallaHtml = $formatParagraphs($fallaRaw, 'Sin falla reportada.');
        $desarrolloHtml = $formatParagraphs($cleanDesarrollo, 'Sin descripción de actividades.');
        $conclusionHtml = $formatParagraphs($conclusionRaw, 'Trabajo en proceso, pendiente de finalización.');

        $inicio = $reporte->fecha_inicio ? $reporte->fecha_inicio->format('H:i') : '--:--';
        $fin = $reporte->fecha_fin ? $reporte->fecha_fin->format('H:i') : '--:--';

        $totalHoras = '0h 0m';
        if ($reporte->fecha_inicio && $reporte->fecha_fin) {
            $diffMins = $reporte->fecha_inicio->diffInMinutes($reporte->fecha_fin);
            $h = floor($diffMins / 60);
            $m = $diffMins % 60;
            $totalHoras = "{$h}h {$m}m";
        }

        $esEnTercero = isset($meta['esEnTercero'])
            ? (bool) $meta['esEnTercero']
            : (bool) ($reporte->hora_salida || $reporte->hora_llegada || $reporte->hora_regreso);
        $salidaBase = $reporte->hora_salida ? $reporte->hora_salida->format('H:i') : '--:--';
        $llegadaSitio = $reporte->hora_llegada ? $reporte->hora_llegada->format('H:i') : '--:--';
        $regresoBase = $reporte->hora_regreso ? $reporte->hora_regreso->format('H:i') : '--:--';
        $arrastreMins = 0;
        if ($reporte->hora_salida && $reporte->hora_llegada && $reporte->hora_llegada->gt($reporte->hora_salida)) {
            $arrastreMins += $reporte->hora_salida->diffInMinutes($reporte->hora_llegada);
        }
        if ($reporte->fecha_fin && $reporte->hora_regreso && $reporte->hora_regreso->gt($reporte->fecha_fin)) {
            $arrastreMins += $reporte->fecha_fin->diffInMinutes($reporte->hora_regreso);
        }
        $tiempoArrastre = sprintf('%dh %dm', (int) floor($arrastreMins / 60), $arrastreMins % 60);
        $tiemposHtml = $esEnTercero
            ? "<div><b>Tiempos:</b> &nbsp;&nbsp; <b>Salida Base:</b> {$salidaBase} &nbsp;&nbsp; <b>Llegada a Sitio:</b> {$llegadaSitio} &nbsp;&nbsp; <b>Inicio:</b> {$inicio} &nbsp;&nbsp; <b>Fin:</b> {$fin} &nbsp;&nbsp; <b>Regreso a Base:</b> {$regresoBase}</div><div style=\"margin-top:4px;\"><b>Trabajo Neto:</b> {$totalHoras} &nbsp;&nbsp;&nbsp;&nbsp; <b>Tiempo de Arrastre:</b> {$tiempoArrastre}</div>"
            : "<b>Tiempos:</b> &nbsp;&nbsp;&nbsp;&nbsp; <b>Inicio:</b> {$inicio} &nbsp;&nbsp;&nbsp;&nbsp; <b>Fin:</b> {$fin} &nbsp;&nbsp;&nbsp;&nbsp; <b>Total:</b> {$totalHoras}";

        // Materiales
        $matsHtml = '';
        if ($reporte->materiales->isNotEmpty()) {
            $matsRows = '';
            foreach ($reporte->materiales as $idx => $mat) {
                $nom = $e($mat->material?->nombre ?? 'Material');
                $cant = $e($mat->cantidad);
                $unidad = $e($mat->material?->unidad_medida ?? 'Pza');
                $num = $idx + 1;
                $matsRows .= "<tr><td style=\"padding:4px;border:1px solid #000;text-align:center;\">{$num}</td><td style=\"padding:4px;border:1px solid #000;\">{$nom}</td><td style=\"padding:4px;border:1px solid #000;text-align:center;\">{$cant}</td><td style=\"padding:4px;border:1px solid #000;text-align:center;\">{$unidad}</td></tr>";
            }
            $matsHtml = "<div style=\"font-weight:bold;font-size:10pt;margin-top:12px;margin-bottom:6px;\">MATERIALES UTILIZADOS</div><table style=\"width:100%;border-collapse:collapse;margin-bottom:14px;font-size:9pt;\"><thead><tr style=\"background:#f1f5f9;\"><th style=\"border:1px solid #000;padding:4px;width:40px;\">Item</th><th style=\"border:1px solid #000;padding:4px;text-align:left;\">Descripción</th><th style=\"border:1px solid #000;padding:4px;width:70px;\">Cantidad</th><th style=\"border:1px solid #000;padding:4px;width:70px;\">Unidad</th></tr></thead><tbody>{$matsRows}</tbody></table>";
        }

        // Localización (opcional: plano / Maps con marcadores C1, C2...) y Evidencias (2 por fila)
        $locMeta = (! empty($meta['localizacion']['habilitada']) && isset($meta['localizacion']['planoIndex']))
            ? $meta['localizacion']
            : null;
        $planoIdx = $locMeta ? (int) $locMeta['planoIndex'] : null;
        $evComentariosMeta = is_array($meta['evidenciaComentarios'] ?? null) ? $meta['evidenciaComentarios'] : [];
        $allEvs = $reporte->evidencias->values();

        $locHtml = '';
        if ($planoIdx !== null && isset($allEvs[$planoIdx])) {
            $planoItem = $allEvs[$planoIdx];
            $rawPlano = null;
            try {
                $rawPlano = $planoItem->pdfImage();
            } catch (\Throwable) {
                $rawPlano = $this->resolveInlineImage($planoItem->ruta ?: $planoItem->url, $planoItem->disco);
            }
            if ($rawPlano && extension_loaded('gd') && preg_match('/^data:image\/[^;]+;base64,(.+)$/', $rawPlano, $pm)) {
                $bin = base64_decode($pm[1]);
                $im = $bin !== false ? @imagecreatefromstring($bin) : false;
                if ($im !== false) {
                    $iw = imagesx($im);
                    $ih = imagesy($im);
                    $rad = max(14, (int) round(min($iw, $ih) * 0.032));
                    $white = imagecolorallocate($im, 255, 255, 255);
                    $red = imagecolorallocate($im, 220, 38, 38);
                    foreach (($locMeta['marcadores'] ?? []) as $mk) {
                        $cx = (int) round(((float) ($mk['x'] ?? 0.5)) * $iw);
                        $cy = (int) round(((float) ($mk['y'] ?? 0.5)) * $ih);
                        $lbl = (string) ($mk['label'] ?? ('C'.(((int) ($mk['evidenciaIndex'] ?? 0)) + 1)));
                        imagefilledellipse($im, $cx, $cy, $rad * 2 + 4, $rad * 2 + 4, $white);
                        imagefilledellipse($im, $cx, $cy, $rad * 2, $rad * 2, $red);
                        $fontId = 4;
                        $tw = imagefontwidth($fontId) * strlen($lbl);
                        $th = imagefontheight($fontId);
                        imagestring($im, $fontId, (int) ($cx - $tw / 2), (int) ($cy - $th / 2), $lbl, $white);
                    }
                    ob_start();
                    imageinterlace($im, false);
                    imagejpeg($im, null, 85);
                    $jpgData = ob_get_clean();
                    imagedestroy($im);
                    if ($jpgData) {
                        $rawPlano = 'data:image/jpeg;base64,'.base64_encode($jpgData);
                    }
                }
            }
            if ($rawPlano) {
                $locHtml = "<div class=\"section-heading\" style=\"margin-top:14px;\">LOCALIZACIÓN</div><div style=\"text-align:center;margin:4px 0 12px 0;page-break-inside:avoid;\"><img src=\"{$rawPlano}\" style=\"max-height:220px;max-width:100%;\" /></div>";
            }
        }

        $evidsParaTabla = $allEvs
            ->filter(fn ($ev, $idx) => $planoIdx === null || $idx !== $planoIdx)
            ->values();

        $evidsHtml = '';
        if ($evidsParaTabla->isNotEmpty()) {
            $evidsRows = '';
            $evPos = 0;
            foreach ($evidsParaTabla->chunk(2) as $pair) {
                $evidsRows .= '<tr style="page-break-inside:avoid;">';
                foreach ($pair as $item) {
                    $imgData = null;
                    try {
                        $imgData = $item->pdfImage();
                    } catch (\Throwable) {
                        $imgData = $this->resolveInlineImage($item->ruta ?: $item->url, $item->disco);
                    }
                    $rawComent = trim((string) ($item->comentario ?? $item->descripcion ?? ($evComentariosMeta[$evPos] ?? '')));
                    $coment = $e($rawComent);
                    $cPrefix = $locMeta ? '<b style="color:#dc2626;">C'.($evPos + 1).'</b>'.($coment !== '' ? ' — ' : '') : '';
                    $evidsRows .= '<td style="width:50%;padding:4px 8px 12px 0;vertical-align:top;">';
                    if ($imgData) {
                        $evidsRows .= "<div style=\"height:175px;text-align:center;background:#f8fafc;padding:2px;\"><img src=\"{$imgData}\" style=\"max-height:170px;max-width:100%;width:auto;height:auto;\" /></div>";
                    }
                    if ($cPrefix !== '' || $coment !== '') {
                        $evidsRows .= "<div style=\"font-size:8.5pt;margin-top:4px;\">{$cPrefix}{$coment}</div>";
                    }
                    $evidsRows .= '</td>';
                    $evPos++;
                }
                if ($pair->count() === 1) {
                    $evidsRows .= '<td style="width:50%;"></td>';
                }
                $evidsRows .= '</tr>';
            }
            $evidsHtml = "<div class=\"section-heading\" style=\"margin-top:14px;margin-bottom:8px;\">EVIDENCIA FOTOGRÁFICA</div><table style=\"width:100%;border-collapse:collapse;\">{$evidsRows}</table>";
        }

        $logoHtml = $logoSrc
            ? "<img src=\"{$logoSrc}\" style=\"max-height:52px;max-width:92%;\" />"
            : "<div style=\"font-size:16pt;font-weight:bold;color:#0f172a;\">".substr($empresaNombre, 0, 4)."</div>";

        $html = "<!DOCTYPE html><html lang=\"es\"><head><meta charset=\"UTF-8\"><style>
            @page { size: letter portrait; margin: 40mm 10mm 10mm 10mm; }
            * { box-sizing: border-box; }
            body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #0f172a; margin: 0; padding: 0; line-height: 1.4; }
            .running-header { position: fixed; top: -30mm; left: 0; right: 0; height: 24mm; }
            .header-box { width: 100%; border-collapse: collapse; border: 1.5pt solid #475569; table-layout: fixed; background: #ffffff; }
            .header-logo-td { width: 26%; height: 22mm; border-right: 1.5pt solid #475569; text-align: center; vertical-align: middle; padding: 3px 6px; background: #ffffff; }
            .header-company-td { width: 55%; height: 9mm; border-right: 1.5pt solid #475569; border-bottom: 1.5pt solid #475569; font-size: 9.5pt; font-weight: bold; text-align: center; vertical-align: middle; padding: 2px 6px; text-transform: uppercase; color: #0f172a; background: #ffffff; }
            .header-page-td { width: 19%; height: 9mm; border-bottom: 1.5pt solid #475569; background: #edf3f8; text-align: center; vertical-align: middle; padding: 2px 4px; font-size: 8pt; font-weight: bold; color: #0f172a; }
            .header-subtitle-td { height: 13mm; border-right: 1.5pt solid #475569; font-size: 9pt; font-weight: bold; text-align: center; vertical-align: middle; padding: 3px 6px; text-transform: uppercase; color: #0f172a; background: #ffffff; }
            .header-folio-td { height: 13mm; background: #1e293b; color: #ffffff; font-size: 8.5pt; font-weight: bold; text-align: center; vertical-align: middle; padding: 3px 4px; }
            .section-heading { font-weight: bold; font-size: 9.5pt; margin-top: 10px; margin-bottom: 4px; text-transform: uppercase; color: #0f172a; page-break-after: avoid; }
            .section-content { font-size: 9pt; margin-bottom: 10px; }
            .meta-grid-table { width: 100%; border-collapse: collapse; font-size: 8.8pt; margin-bottom: 8px; }
            .meta-grid-table td { padding: 2px 4px; vertical-align: top; color: #0f172a; }
            .separator-line { border: none; border-top: 1.5pt solid #334155; margin: 8px 0 10px 0; }
            .tiempos-line { font-size: 9pt; margin-top: 8px; margin-bottom: 12px; page-break-inside: avoid; }
            .signatures-spacer { height: 22mm; page-break-inside: avoid; }
        </style></head><body>
            <div class=\"running-header\">
                <table class=\"header-box\">
                    <tr>
                        <td rowspan=\"2\" class=\"header-logo-td\">{$logoHtml}</td>
                        <td class=\"header-company-td\">{$empresaNombre}</td>
                        <td class=\"header-page-td\">&nbsp;</td>
                    </tr>
                    <tr>
                        <td class=\"header-subtitle-td\">{$subtituloReporte}</td>
                        <td class=\"header-folio-td\">{$folio}</td>
                    </tr>
                </table>
            </div>

            <div class=\"section-heading\">DATOS GENERALES</div>
            <table class=\"meta-grid-table\">
                <tr><td style=\"width:50%;\"><b>Responsable:</b> {$creador}</td><td style=\"width:50%;\"><b>OT/OC/Ticket:</b> {$origenFolio}</td></tr>
                <tr><td><b>Puesto:</b> {$puesto}</td><td><b>Área:</b> {$areaNombre}</td></tr>
                <tr><td><b>No. Empleado:</b> {$numEmpleado}</td><td><b>Responsable de Área:</b> {$responsableArea}</td></tr>
                <tr><td><b>Fecha:</b> {$fecha}</td><td><b>Correos:</b> {$correo}</td></tr>
            </table>

            <hr class=\"separator-line\" />

            <div class=\"section-heading\">DESCRIPCIÓN DE LA FALLA REPORTADA</div>
            <div class=\"section-content\">{$fallaHtml}</div>

            <div class=\"section-heading\">DESCRIPCIÓN DEL SERVICIO</div>
            <div class=\"section-content\">{$desarrolloHtml}</div>

            <div class=\"section-heading\">CONCLUSIÓN DEL SERVICIO</div>
            <div class=\"section-content\">{$conclusionHtml}</div>

            <div class=\"tiempos-line\">
                {$tiemposHtml}
            </div>

            {$matsHtml}
            {$locHtml}
            {$evidsHtml}

            <div class=\"signatures-spacer\"></div>
        </body></html>";

        if (! class_exists('Dompdf\\Dompdf')) {
            $manualAutoload = base_path('vendor/dompdf/dompdf/src/Autoloader.php');
            if (file_exists($manualAutoload)) {
                require_once $manualAutoload;
                if (class_exists('Dompdf\\Autoloader')) {
                    \Dompdf\Autoloader::register();
                }
            }
        }

        if (class_exists('Dompdf\\Dompdf')) {
            $options = class_exists('Dompdf\\Options')
                ? new \Dompdf\Options([
                    'isRemoteEnabled' => false,
                    'isHtml5ParserEnabled' => true,
                    'defaultFont' => 'DejaVu Sans',
                ])
                : null;
            $dompdf = $options ? new \Dompdf\Dompdf($options) : new \Dompdf\Dompdf();
            $dompdf->loadHtml($html);
            $dompdf->setPaper('letter', 'portrait');
            $dompdf->render();

            // Estampar "PÁGINA: X de Y" centrado en la celda superior derecha (#edf3f8) en todas las páginas
            $canvas = $dompdf->getCanvas();
            $fontMetrics = $dompdf->getFontMetrics();
            $font = $fontMetrics->getFont('DejaVu Sans', 'bold') ?: $fontMetrics->getFont('Helvetica', 'bold');
            $canvas->page_text(496.0, 36.2, 'PÁGINA: {PAGE_NUM} de {PAGE_COUNT}', $font, 8.0, [0.06, 0.09, 0.16]);

            // Anclar firmas al pie de la última página
            $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) {
                if ((int) $pageNumber !== (int) $pageCount) {
                    return;
                }
                $fontBold = $fontMetrics->getFont('DejaVu Sans', 'bold') ?: $fontMetrics->getFont('Helvetica', 'bold');
                $color = [0.06, 0.09, 0.16];
                $leftX = 28.35;
                $sigW = 244.0;
                $rightX = 612.0 - 28.35 - $sigW;
                $subW = $fontMetrics->getTextWidth('NOMBRE Y FIRMA', $fontBold, 8.0);

                $canvas->text($leftX, 710.0, 'Revisó:', $fontBold, 9.0, $color);
                $canvas->line($leftX, 747.0, $leftX + $sigW, 747.0, $color, 1.0);
                $canvas->text($leftX + ($sigW - $subW) / 2.0, 751.0, 'NOMBRE Y FIRMA', $fontBold, 8.0, $color);

                $canvas->text($rightX, 710.0, 'Elaboró:', $fontBold, 9.0, $color);
                $canvas->line($rightX, 747.0, $rightX + $sigW, 747.0, $color, 1.0);
                $canvas->text($rightX + ($sigW - $subW) / 2.0, 751.0, 'NOMBRE Y FIRMA', $fontBold, 8.0, $color);
            });

            return new class($dompdf) {
                public function __construct(private \Dompdf\Dompdf $dompdf) {}
                public function output(): string {
                    return (string) $this->dompdf->output();
                }
                public function download(string $filename = 'document.pdf') {
                    return response($this->output(), 200, [
                        'Content-Type' => 'application/pdf',
                        'Content-Disposition' => "attachment; filename=\"{$filename}\"",
                    ]);
                }
            };
        }

        // Fallback nativo: si DomPDF no está en vendor, usar ReportePdfService (cero dependencias externas)
        return new \App\Services\ReportePdfService($reporte);
    }

    public function pdf(Request $request, Reporte $reporte): Response
    {
        $this->ensureOwnDependencia($request, $reporte);

        try {
            $pdf = $this->renderPdfObject($reporte);
            return $pdf->download($reporte->folio.'.pdf');
        } catch (\Throwable $e) {
            Log::warning('renderPdfObject falló para reporte '.$reporte->id.', usando ReportePdfService nativo: '.$e->getMessage());
            try {
                $nativePdf = new \App\Services\ReportePdfService($reporte);
                return $nativePdf->download($reporte->folio.'.pdf');
            } catch (\Throwable $e2) {
                Log::error('ReportePdfService también falló: '.$e2->getMessage());
                abort(500, 'Error al generar el PDF.');
            }
        }
    }

    public function enviarCorreo(Request $request, Reporte $reporte): JsonResponse
    {
        $this->ensureOwnDependencia($request, $reporte);

        $request->validate([
            'destinatarios' => 'required|array|min:1',
            'destinatarios.*' => 'required|email',
            'comentario' => 'nullable|string|max:500',
        ]);

        $destinatarios = array_values(array_filter(
            array_map('trim', (array) $request->input('destinatarios')),
            fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)
        ));

        if (empty($destinatarios)) {
            return response()->json(['message' => 'Proporciona al menos un correo electrónico válido.'], 422);
        }

        $empresaReporte = $reporte->dependencia ?? Dependencia::withoutGlobalScopes()->find($reporte->dependencia_id);
        $usarSmtpEmpresa = $empresaReporte && $empresaReporte->tieneSmtpConfigurado();

        if (! $usarSmtpEmpresa) {
            if (! (app()->runningUnitTests() && app(CorreoAutomatizadoService::class)->habilitado('reporte'))) {
                return response()->json([
                    'message' => 'Para enviar reportes por correo, primero configura y activa el correo saliente (SMTP) de tu empresa en la sección Mi Perfil.',
                ], 422);
            }
        }

        try {
            $pdfContent = $this->renderPdfObject($reporte)->output();
            $comentario = $request->input('comentario');

            if ($usarSmtpEmpresa && $empresaReporte) {
                $mailer = $empresaReporte->configurarMailerDinamico();
                $fromAddress = $empresaReporte->smtpFromAddress();
                Mail::mailer($mailer)->to($destinatarios)->send(new ReportePdfMail($reporte, $pdfContent, $comentario));
            } else {
                $mailer = config('mail.default');
                $fromAddress = config('mail.from.address');
                Mail::to($destinatarios)->send(new ReportePdfMail($reporte, $pdfContent, $comentario));
            }

            return response()->json([
                'message' => 'Reporte en PDF enviado exitosamente por correo.',
                'destinatarios' => $destinatarios,
                'mailer' => $mailer,
                'from' => $fromAddress,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error al enviar reporte por correo: ' . $e->getMessage(), [
                'reporte_id' => $reporte->id,
                'destinatarios' => $destinatarios,
            ]);

            return response()->json([
                'message' => 'No se pudo enviar el correo. Revisa la configuración SMTP de tu empresa.',
            ], 500);
        }
    }
}
