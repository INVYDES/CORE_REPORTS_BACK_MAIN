<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RecursoPlataforma;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class RecursoPlataformaController extends Controller
{
    public function publicIndex(): JsonResponse
    {
        RecursoPlataforma::ensureSchema();

        $items = RecursoPlataforma::where('publicado', true)
            ->orderBy('orden')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'tutoriales' => $items->where('tipo', 'tutorial')->values(),
            'manuales' => $items->where('tipo', 'manual')->values(),
            'blog' => $items->where('tipo', 'blog')->values(),
            'eventos' => $items->where('tipo', 'evento')->values(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        RecursoPlataforma::ensureSchema();

        $q = RecursoPlataforma::query();
        if ($request->filled('tipo')) {
            $q->where('tipo', $request->string('tipo'));
        }

        return response()->json(
            $q->orderBy('orden')->orderByDesc('id')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        RecursoPlataforma::ensureSchema();

        $data = $request->validate([
            'tipo' => 'required|in:tutorial,manual,blog,evento',
            'titulo' => 'required|string|max:200',
            'descripcion' => 'nullable|string',
            'contenido' => 'nullable|string',
            'url' => 'nullable|string|max:500',
            'archivo' => 'nullable|file|mimes:pdf,doc,docx|max:20480',
            'fecha_evento' => 'nullable|date',
            'lugar_evento' => 'nullable|string|max:200',
            'publicado' => 'sometimes|boolean',
            'orden' => 'sometimes|integer',
        ]);

        if ($data['tipo'] === 'tutorial' && empty($data['url'])) {
            return response()->json(['message' => 'El tutorial requiere el enlace de YouTube.'], 422);
        }
        if ($data['tipo'] === 'manual' && ! $request->hasFile('archivo') && empty($data['url'])) {
            return response()->json(['message' => 'Sube un archivo de manual (PDF o Word) o indica un enlace.'], 422);
        }

        $archivoRuta = null;
        $archivoNombre = null;
        if ($request->hasFile('archivo')) {
            $file = $request->file('archivo');
            $archivoNombre = $file->getClientOriginalName();
            $archivoRuta = Storage::disk('public')->putFile('recursos/manuales', $file);
        }

        $recurso = RecursoPlataforma::create([
            'tipo' => $data['tipo'],
            'titulo' => trim($data['titulo']),
            'descripcion' => $data['descripcion'] ?? null,
            'contenido' => $data['contenido'] ?? null,
            'url' => isset($data['url']) ? trim($data['url']) : null,
            'archivo_ruta' => $archivoRuta,
            'archivo_nombre' => $archivoNombre,
            'fecha_evento' => $data['fecha_evento'] ?? null,
            'lugar_evento' => $data['lugar_evento'] ?? null,
            'publicado' => $request->boolean('publicado', true),
            'orden' => (int) ($data['orden'] ?? 0),
        ]);

        return response()->json($recurso, 201);
    }

    public function update(Request $request, RecursoPlataforma $recurso): JsonResponse
    {
        RecursoPlataforma::ensureSchema();

        $data = $request->validate([
            'titulo' => 'sometimes|string|max:200',
            'descripcion' => 'sometimes|nullable|string',
            'contenido' => 'sometimes|nullable|string',
            'url' => 'sometimes|nullable|string|max:500',
            'fecha_evento' => 'sometimes|nullable|date',
            'lugar_evento' => 'sometimes|nullable|string|max:200',
            'publicado' => 'sometimes|boolean',
            'orden' => 'sometimes|integer',
        ]);

        if (isset($data['titulo'])) {
            $data['titulo'] = trim($data['titulo']);
        }
        if (array_key_exists('url', $data) && $data['url'] !== null) {
            $data['url'] = trim($data['url']);
        }

        $recurso->forceFill($data)->save();

        return response()->json($recurso);
    }

    public function destroy(RecursoPlataforma $recurso): JsonResponse
    {
        RecursoPlataforma::ensureSchema();

        if ($recurso->archivo_ruta) {
            try {
                Storage::disk('public')->delete($recurso->archivo_ruta);
            } catch (\Throwable) {
                // no-op
            }
        }
        $recurso->delete();

        return response()->json(['message' => 'deleted']);
    }
}

