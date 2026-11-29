<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dependencia;
use App\Models\Licencia;
use App\Services\LicenciaService;
use App\Services\MercadoPagoBricksService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class PagosBricksController extends Controller
{
    public function __construct(
        private LicenciaService $licencias,
        private MercadoPagoBricksService $bricks,
    ) {}

    /**
     * Informa al frontend si Checkout Bricks está activo (bandera USE_CHECKOUT_BRICKS)
     * y devuelve la Public Key cuando corresponde.
     */
    public function config(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->bricks->configPublica(),
        ]);
    }

    /**
     * Inicializa un intento de Payment Brick: el servidor determina el precio real
     * del plan y periodo directamente desde la base de datos.
     */
    public function inicializar(Request $request): JsonResponse
    {
        $user = $this->usuario($request);

        if (! $user->isAdminTec() && ! $user->isAdminCom()) {
            return response()->json([
                'success' => false,
                'message' => 'Solo los administradores de la empresa pueden contratar o renovar licencias.',
            ], 403);
        }

        $cfg = $this->bricks->configPublica();
        if (! $cfg['bricks_disponible']) {
            return response()->json([
                'success' => false,
                'message' => 'Checkout Bricks no está activo o faltan credenciales de Mercado Pago.',
            ], 503);
        }

        $data = $request->validate([
            'plan_id' => 'nullable|integer|min:1',
            'licenciaToken' => 'nullable|string|max:500',
            'periodo' => ['required', 'string', Rule::in(['mensual', 'anual'])],
            'dependencia_id' => 'nullable|integer|min:1',
        ]);

        $dependencia = $this->resolverDependenciaAutorizada($user, $data['dependencia_id'] ?? null);
        if (! $dependencia instanceof Dependencia) {
            return response()->json(['success' => false, 'message' => 'Dependencia no autorizada o no encontrada.'], 403);
        }

        $licencia = $this->resolverPlan($data['plan_id'] ?? null, $data['licenciaToken'] ?? null);
        if (! $licencia instanceof Licencia || ($licencia->exists && ! $licencia->activo)) {
            return response()->json(['success' => false, 'message' => 'Plan no válido o inactivo.'], 404);
        }

        if ($this->licencias->esPlanGratuito($licencia)) {
            return response()->json([
                'success' => false,
                'message' => 'El plan gratuito no requiere pasarela de pago.',
            ], 422);
        }

        try {
            $init = $this->bricks->inicializar(
                $dependencia,
                $licencia,
                $data['periodo'],
                trim((string) ($user->nombre.' '.$user->apellidos)) ?: $dependencia->nombre,
                (string) ($user->email ?: $dependencia->correo_contacto),
            );

            return response()->json([
                'success' => true,
                'data' => $init,
            ]);
        } catch (\Throwable $e) {
            Log::error('Error inicializando Checkout Bricks', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'No se pudo inicializar el formulario de pago.',
            ], 502);
        }
    }

    /**
     * Procesa el pago enviado desde Payment Brick (onSubmit) y devuelve el payment_id
     * para renderizar Status Screen Brick en la misma pantalla.
     */
    public function procesar(Request $request): JsonResponse
    {
        $user = $this->usuario($request);

        if (! $user->isAdminTec() && ! $user->isAdminCom()) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permisos para procesar pagos de esta empresa.',
            ], 403);
        }

        $cfg = $this->bricks->configPublica();
        if (! $cfg['bricks_disponible']) {
            return response()->json([
                'success' => false,
                'message' => 'Checkout Bricks no está habilitado actualmente.',
            ], 503);
        }

        $data = $request->validate([
            'plan_id' => 'nullable|integer|min:1',
            'licenciaToken' => 'nullable|string|max:500',
            'periodo' => ['required', 'string', Rule::in(['mensual', 'anual'])],
            'dependencia_id' => 'nullable|integer|min:1',
            'idempotency_key' => 'nullable|string|max:120',
            'selectedPaymentMethod' => 'nullable|string|max:60',
            'formData' => 'required|array',
            'formData.payment_method_id' => 'required|string|max:60',
            'formData.token' => 'nullable|string|max:255',
            'formData.issuer_id' => 'nullable|max:40',
            'formData.installments' => 'nullable|integer|min:1|max:24',
            'formData.payer' => 'nullable|array',
            'formData.payer.email' => 'nullable|email|max:180',
            'formData.payer.first_name' => 'nullable|string|max:120',
            'formData.payer.last_name' => 'nullable|string|max:120',
            'formData.payer.entity_type' => 'nullable|string|max:40',
            'formData.payer.identification' => 'nullable|array',
            'formData.payer.address' => 'nullable|array',
        ]);

        $dependencia = $this->resolverDependenciaAutorizada($user, $data['dependencia_id'] ?? null);
        if (! $dependencia instanceof Dependencia) {
            return response()->json(['success' => false, 'message' => 'Dependencia no autorizada.'], 403);
        }

        $licencia = $this->resolverPlan($data['plan_id'] ?? null, $data['licenciaToken'] ?? null);
        if (! $licencia instanceof Licencia || ($licencia->exists && ! $licencia->activo)) {
            return response()->json(['success' => false, 'message' => 'Plan no válido o inactivo.'], 404);
        }

        $idempotencyKey = trim((string) ($request->header('X-Idempotency-Key') ?: ($data['idempotency_key'] ?? '')));

        try {
            $resultado = $this->bricks->procesarPago(
                $dependencia,
                $licencia,
                $data['periodo'],
                (string) ($user->email ?: $dependencia->correo_contacto),
                (array) $data['formData'],
                $idempotencyKey !== '' ? $idempotencyKey : null,
            );

            return response()->json([
                'success' => true,
                'data' => $resultado,
            ]);
        } catch (\RuntimeException $e) {
            $http = $e->getCode() === 422 ? 422 : 502;

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $http);
        } catch (\Throwable $e) {
            Log::error('Error procesando pago Checkout Bricks', [
                'dependencia_id' => $dependencia->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No pudimos procesar el pago. Verifica los datos e intenta nuevamente.',
            ], 502);
        }
    }

    private function resolverDependenciaAutorizada(object $user, ?int $dependenciaIdSolicitada): ?Dependencia
    {
        $depIdUsuario = (int) ($user->dependencia_id ?? 0);

        if ($depIdUsuario <= 0) {
            return null;
        }

        // Seguridad multi-tenant: si el frontend envía dependencia_id, debe coincidir con la sesión.
        if ($dependenciaIdSolicitada !== null && $dependenciaIdSolicitada !== $depIdUsuario) {
            return null;
        }

        return Dependencia::find($depIdUsuario);
    }

    private function resolverPlan(?int $planId, ?string $licenciaToken): ?Licencia
    {
        if ($licenciaToken) {
            $resuelta = $this->licencias->resolverTokenLicencia($licenciaToken);
            if ($resuelta instanceof Licencia) {
                return $resuelta;
            }
        }

        if ($planId !== null && $planId > 0) {
            return $this->licencias->resolverLicencia($planId);
        }

        return null;
    }
}

