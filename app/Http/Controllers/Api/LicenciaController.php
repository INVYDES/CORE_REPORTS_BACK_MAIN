<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Dependencia;
use App\Models\Licencia;
use App\Models\PagoLicencia;
use App\Services\LicenciaService;
use App\Services\MercadoPagoCuentaService;
use App\Services\ActivacionPagoService;
use App\Services\PagoTarjetaService;
use App\Services\PayPalService;
use App\Pagos\PasarelasPago;
use App\Support\PagoReferencia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MercadoPago\Client\Payment\PaymentClient;

class LicenciaController extends Controller
{
    public function __construct(
        private LicenciaService $licencias,
        private MercadoPagoCuentaService $cuenta,
        private PasarelasPago $pasarelas,
        private PayPalService $paypal,
        private ActivacionPagoService $activacion,
        private PagoTarjetaService $tarjeta,
    ) {
    }

    /** Catálogo público de planes. */
    public function disponibles(): JsonResponse
    {
        $licencias = Licencia::where('activo', true)
            ->orderBy('precio')
            ->get()
            ->map(fn ($l) => $this->formatearLicencia($l, 'db'));

        if ($licencias->isEmpty()) {
            // values(): el catálogo de respaldo viene indexado por id (1..7) y sin
            // esto se serializaba como objeto en lugar de lista.
            $licencias = collect($this->licencias->catalogoFallback())
                ->map(fn ($l) => $this->formatearLicencia($l, 'fallback'))
                ->values();
        }

        return response()->json(['success' => true, 'data' => $licencias]);
    }

    private function formatearLicencia(Licencia $licencia, string $origen): array
    {
        return [
            'id' => (int) $licencia->id,
            'token' => $this->licencias->tokenLicencia($licencia),
            'nombre' => $licencia->nombre,
            'codigo' => $licencia->codigo,
            'tipo' => $licencia->tipo,
            'max_usuarios' => (int) $licencia->max_usuarios,
            'max_admins' => $this->licencias->maxAdmins($licencia),
            'max_reportes_mensuales' => (int) $licencia->max_reportes_mensuales,
            'precio' => (float) $licencia->precio,
            'precio_anual' => $licencia->precio_anual !== null ? (float) $licencia->precio_anual : null,
            'dias_prueba' => (int) $licencia->dias_prueba,
            'descripcion' => $licencia->descripcion,
            'origen' => $origen,
        ];
    }

    public function comprarLicenciaMercadoPagoToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'licenciaToken' => 'required|string|max:500',
        ]);

        $licencia = $this->licencias->resolverTokenLicencia($data['licenciaToken']);

        if (! $licencia instanceof Licencia) {
            return response()->json([
                'success' => false,
                'message' => 'El plan seleccionado no es válido o venció. Recarga la página e intenta de nuevo.',
            ], 422);
        }

        return $this->comprarLicenciaMercadoPago($request, (int) $licencia->id);
    }

    public function comprarLicenciaMercadoPago(Request $request, int $licenciaId): JsonResponse
    {
        $user = $this->usuario($request);

        // Solo los administradores de la empresa pueden cambiar o comprar el plan.
        if (! $user->isAdminTec() && ! $user->isAdminCom()) {
            return response()->json(['success' => false, 'message' => 'No tienes permisos para cambiar el plan de la empresa.'], 403);
        }

        $dependencia = $user->dependencia;

        if (! $dependencia instanceof Dependencia) {
            return response()->json(['success' => false, 'message' => 'Dependencia no encontrada'], 404);
        }

        $licencia = $this->licencias->resolverLicencia($licenciaId);

        if ($licencia === null || ($licencia->exists && ! $licencia->activo)) {
            return response()->json(['success' => false, 'message' => 'Licencia no encontrada'], 404);
        }

        // Plan gratuito: activación directa, sin pasarela y sin fecha de expiración.
        if ($this->licencias->esPlanGratuito($licencia)) {
            // No permitir "bajar" a gratis mientras haya un plan de pago vigente:
            // activarLicencia borraría la fecha de expiración ya pagada.
            // Durante el mes de prueba de un plan de pago (aún sin pagar) sí se
            // permite cambiar a gratis.
            $enPrueba = $dependencia->suscripcion?->estado === 'trial';
            if (! $enPrueba
                && $dependencia->tipo_licencia !== 'trial'
                && $dependencia->fecha_expiracion
                && $dependencia->fecha_expiracion->copy()->endOfDay()->isFuture()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tu empresa tiene un plan de pago vigente. Podrás cambiar al plan gratuito cuando venza.',
                ], 422);
            }

            $this->licencias->activarLicencia($dependencia, $licencia, 'gratis', 0);

            return response()->json([
                'success' => true,
                'message' => 'Plan gratuito activado',
                'pasarela' => 'none',
            ]);
        }

        $codigo = $request->input('pasarela');
        if ($codigo !== null && ! in_array($codigo, $this->pasarelas->codigos(), true)) {
            return response()->json(['success' => false, 'message' => 'Forma de pago no válida.'], 422);
        }

        $pasarela = $this->pasarelas->elegir($codigo);
        if ($pasarela === null) {
            return response()->json([
                'success' => false,
                'message' => $codigo
                    ? 'Esa forma de pago no está disponible por ahora. Elige otra.'
                    : 'Los pagos en línea no están disponibles por ahora. Intenta más tarde o contacta a soporte.',
            ], 503);
        }

        try {
            $cobro = $pasarela->crearCobro($dependencia, $licencia, (string) $user->nombre, (string) $user->email);

            return response()->json([
                'success' => true,
                'init_point' => $cobro['url'],
                'preference_id' => $cobro['referencia'],
                'pasarela' => $pasarela->codigo(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Error iniciando el cobro', ['pasarela' => $pasarela->codigo(), 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Error al iniciar el pago. Intenta de nuevo.'], 502);
        }
    }

    /** Formas de pago disponibles para el cliente (público: también se usan en el registro). */
    public function pasarelasDisponibles(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->pasarelas->listaPublica()]);
    }

    /**
     * Datos para la pantalla de pago con tarjeta: plan, monto y la Public Key
     * con la que el navegador carga el formulario seguro de Mercado Pago.
     * Público: el cliente puede llegar recién registrado, sin sesión.
     */
    public function intentoTarjeta(string $codigo): JsonResponse
    {
        $intento = $this->tarjeta->buscarIntento($codigo);

        if (! $intento) {
            return response()->json(['success' => false, 'message' => 'El enlace de pago no es válido.'], 404);
        }

        $licencia = $intento->licencia_id
            ? Licencia::find($intento->licencia_id)
            : $this->licencias->resolverLicencia((int) (PagoReferencia::parsear($intento->external_reference)['licencia'] ?? 0));
        $dependencia = Dependencia::find($intento->dependencia_id);

        return response()->json([
            'success' => true,
            'data' => [
                'estado' => $intento->procesado_en !== null ? 'aprobado' : 'pendiente',
                'plan' => $licencia?->nombre,
                'monto' => (float) $intento->monto,
                'moneda' => $intento->moneda ?: 'MXN',
                'empresa' => $dependencia?->nombre,
                'email' => $dependencia?->correo_contacto,
                'public_key' => $this->tarjeta->disponible() ? $this->cuenta->publicKey() : null,
            ],
        ]);
    }

    /** Cobra el intento con el token de tarjeta que generó el formulario de Mercado Pago. */
    public function pagarTarjeta(Request $request, string $codigo): JsonResponse
    {
        $datos = $request->validate([
            'token' => 'required|string|max:255',
            'payment_method_id' => 'required|string|max:50',
            'issuer_id' => 'nullable|max:20',
            'installments' => 'nullable|integer|min:1|max:24',
            'payer.email' => 'nullable|email|max:150',
            'payer.identification.type' => 'nullable|string|max:20',
            'payer.identification.number' => 'nullable|string|max:30',
        ]);

        $intento = $this->tarjeta->buscarIntento($codigo);
        if (! $intento) {
            return response()->json(['success' => false, 'message' => 'El enlace de pago no es válido.'], 404);
        }

        if (! $this->tarjeta->disponible()) {
            return response()->json([
                'success' => false,
                'message' => 'El pago con tarjeta no está disponible por ahora.',
            ], 503);
        }

        try {
            $resultado = $this->tarjeta->cobrar($intento, $datos);
        } catch (\Throwable $e) {
            Log::error('Error cobrando con tarjeta', ['intento' => $intento->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'No pudimos procesar el pago. Intenta de nuevo.'], 502);
        }

        return response()->json(['success' => $resultado['estado'] !== 'rechazado', 'data' => $resultado]);
    }

    /**
     * PayPal regresa al cliente con ?token={orden}. Aquí se captura el cobro y se
     * activa la licencia. Es público porque el cliente puede volver sin sesión
     * (p. ej. pagó al registrarse); solo actúa sobre órdenes creadas por CsRecords
     * y verifica monto y moneda antes de activar.
     */
    public function capturarPayPal(Request $request): JsonResponse
    {
        $data = $request->validate(['order_id' => 'required|string|max:64|regex:/^[A-Za-z0-9-]+$/']);
        $ordenId = $data['order_id'];

        $pendiente = PagoLicencia::where('preferencia_id', $ordenId)->where('metodo', 'paypal')->latest()->first();
        if (! $pendiente) {
            return response()->json(['success' => false, 'message' => 'Pago no encontrado.'], 404);
        }

        if ($pendiente->procesado_en !== null) {
            return response()->json(['success' => true, 'data' => ['status' => 'aprobado']]);
        }

        try {
            $orden = $this->paypal->capturarOrden($ordenId);
        } catch (\Throwable $e) {
            Log::error('Error capturando PayPal', ['orden' => $ordenId, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'No pudimos confirmar el pago con PayPal.'], 502);
        }

        $captura = $orden['purchase_units'][0]['payments']['captures'][0] ?? null;
        $estado = (string) ($captura['status'] ?? $orden['status'] ?? '');

        if ($captura === null || $estado !== 'COMPLETED') {
            $pendiente->update(['estado' => in_array($estado, ['DECLINED', 'FAILED'], true) ? 'rechazado' : 'pendiente']);

            return response()->json([
                'success' => true,
                'data' => ['status' => in_array($estado, ['DECLINED', 'FAILED'], true) ? 'rechazado' : 'pendiente'],
            ]);
        }

        $moneda = (string) ($captura['amount']['currency_code'] ?? '');
        $monto = (float) ($captura['amount']['value'] ?? 0);

        // El cobro debe ser por lo que CsRecords pidió: misma moneda y monto.
        if ($moneda !== 'MXN' || abs($monto - (float) $pendiente->monto) > 0.009) {
            Log::error('PayPal: monto o moneda no coinciden', [
                'orden' => $ordenId, 'esperado' => (float) $pendiente->monto, 'cobrado' => $monto, 'moneda' => $moneda,
            ]);

            return response()->json(['success' => false, 'message' => 'El pago no coincide con el plan. Contacta a soporte.'], 422);
        }

        $this->activacion->registrarAprobado('paypal', (string) $captura['id'], (string) $pendiente->external_reference, $monto, $ordenId);

        return response()->json(['success' => true, 'data' => ['status' => 'aprobado']]);
    }

    public function webhookMercadoPago(Request $request): JsonResponse
    {
        try {
            $secret = trim((string) $this->cuenta->webhookSecret());
            if ($secret === '' || ! $this->firmaValida($request, $secret)) {
                Log::warning('Webhook MP rechazado: firma inválida o secreto no configurado', ['ip' => $request->ip()]);

                return response()->json(['message' => 'Firma inválida.'], 401);
            }

            $payload = $request->all();
            $tipo = $payload['type'] ?? $payload['topic'] ?? $request->query('type') ?? $request->query('topic');
            $paymentId = $payload['data']['id'] ?? $request->query('data.id') ?? $request->query('id');

            if ($tipo !== 'payment' || empty($paymentId)) {
                return response()->json(['status' => 'ok'], 200);
            }

            $this->cuenta->aplicar();
            $payment = (new PaymentClient)->get((int) $paymentId);

            if ($payment->status === 'approved') {
                $this->procesarPagoAprobado($payment, (string) $paymentId);
            } else {
                PagoLicencia::where('payment_id', (string) $paymentId)
                    ->update(['estado' => in_array($payment->status, ['rejected', 'cancelled'], true) ? $payment->status : 'pendiente']);
            }

            return response()->json(['status' => 'ok'], 200);
        } catch (\Throwable $e) {
            Log::error('Error en webhook MP', ['error' => $e->getMessage()]);

            return response()->json(['status' => 'ok'], 200);
        }
    }

    public function verificarPagoMercadoPago(Request $request, string $paymentId): JsonResponse
    {
        try {
            $dependenciaId = (int) $this->usuario($request)->dependencia_id;

            $this->cuenta->aplicar();
            $payment = (new PaymentClient)->get((int) $paymentId);

            if (! PagoReferencia::perteneceA($payment->external_reference ?? null, $dependenciaId)) {
                return response()->json(['success' => false, 'message' => 'Pago no encontrado'], 404);
            }

            if ($payment->status === 'approved') {
                $this->procesarPagoAprobado($payment, (string) $paymentId);
            }

            $dependencia = Dependencia::find($dependenciaId);

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $payment->id,
                    'status' => $payment->status,
                    'status_detail' => $payment->status_detail ?? '',
                    'amount' => $payment->transaction_amount,
                    'approved' => $payment->status === 'approved',
                    'external_reference' => $payment->external_reference ?? null,
                    'licencia' => $dependencia ? [
                        'tipo_licencia' => $dependencia->tipo_licencia,
                        'fecha_expiracion' => $dependencia->fecha_expiracion?->format('Y-m-d'),
                        'activa' => $dependencia->activa,
                    ] : null,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Error verificando pago MP', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'Error al verificar el pago'], 502);
        }
    }

    private function procesarPagoAprobado(object $payment, string $paymentId): void
    {
        // Solo cuentan los pagos cobrados en la cuenta configurada en Plataforma.
        if (! $this->cuenta->esCuentaPropia(isset($payment->collector_id) ? (int) $payment->collector_id : null)) {
            Log::warning('Pago MP cobrado en otra cuenta: se ignora', [
                'payment_id' => $paymentId,
                'collector_id' => $payment->collector_id ?? null,
            ]);

            return;
        }

        $this->activacion->registrarAprobado(
            'mercadopago',
            $paymentId,
            (string) ($payment->external_reference ?? ''),
            (float) ($payment->transaction_amount ?? 0),
        );
    }

    private function firmaValida(Request $request, string $secret): bool
    {
        $signature = (string) $request->header('x-signature', '');

        if ($signature === '') {
            return false;
        }

        $partes = [];
        foreach (explode(',', $signature) as $parte) {
            $segmento = explode('=', trim($parte), 2);
            if (count($segmento) === 2) {
                $partes[$segmento[0]] = $segmento[1];
            }
        }

        $ts = $partes['ts'] ?? '';
        $v1 = $partes['v1'] ?? '';
        $dataId = (string) ($request->query('data.id') ?? $request->input('data.id', ''));
        $requestId = (string) $request->header('x-request-id', '');

        if ($ts === '' || $v1 === '' || $dataId === '') {
            return false;
        }

        $manifest = "id:{$dataId};request-id:{$requestId};ts:{$ts};";
        $esperada = hash_hmac('sha256', $manifest, $secret);

        return hash_equals($esperada, strtolower($v1));
    }
}
