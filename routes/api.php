<?php

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AreaController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConfigPanelController;
use App\Http\Controllers\Api\ConfiguracionPagosController;
use App\Http\Controllers\Api\ContratoController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DependenciaController;
use App\Http\Controllers\Api\EmpresaController;
use App\Http\Controllers\Api\EncuestaController;
use App\Http\Controllers\Api\EquipoController;
use App\Http\Controllers\Api\EvidenciaController;
use App\Http\Controllers\Api\IaController;
use App\Http\Controllers\Api\HistoryController;
use App\Http\Controllers\Api\LicenciaController;
use App\Http\Controllers\Api\MaterialController;
use App\Http\Controllers\Api\NotificacionController;
use App\Http\Controllers\Api\PagosBricksController;
use App\Http\Controllers\Api\PlataformaController;
use App\Http\Controllers\Api\PublicTicketController;
use App\Http\Controllers\Api\RecursoPlataformaController;
use App\Http\Controllers\Api\ReporteController;
use App\Http\Controllers\Api\ServicioController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\UsuarioController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Auth: throttle estricto anti brute-force
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/login', [AuthController::class, 'login']);
    });

    Route::middleware('throttle:verificacion')->group(function () {
        Route::post('/auth/verificar-codigo', [AuthController::class, 'verificarCodigo']);
        Route::post('/auth/verificar-enlace', [AuthController::class, 'verificarEnlace']);
        Route::post('/auth/reenviar-verificacion', [AuthController::class, 'reenviarVerificacion']);
    });

    Route::middleware('throttle:recuperacion')->group(function () {
        Route::post('/auth/olvide-password', [AuthController::class, 'olvidePassword']);
        Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);
    });

    // Registro público: 3/min por IP
    Route::middleware('throttle:registro')->group(function () {
        Route::post('/public/register-compania', [AuthController::class, 'registerCompania']);
    });

    // Webhooks: fuera de auth, con rate limit y firma verificada en el controlador
    Route::middleware('throttle:webhook')->group(function () {
        Route::post('/mercadopago/licencia-webhook', [LicenciaController::class, 'webhookMercadoPago']);
        Route::post('/licencias/webhook/mercadopago', [LicenciaController::class, 'webhookMercadoPago']);
    });

    // Catálogo de licencias y formas de pago: público
    Route::get('/licencias/disponibles', [LicenciaController::class, 'disponibles']);
    Route::get('/licencias/pasarelas', [LicenciaController::class, 'pasarelasDisponibles']);

    // Regreso de PayPal: captura el cobro (sin sesión, con límite de peticiones)
    Route::middleware('throttle:webhook')->post('/licencias/paypal/capturar', [LicenciaController::class, 'capturarPayPal']);

    // Pago con tarjeta en la pantalla de CsRecords (formulario seguro de Mercado Pago)
    Route::get('/licencias/intento/{codigo}', [LicenciaController::class, 'intentoTarjeta']);
    Route::middleware('throttle:webhook')->post('/licencias/intento/{codigo}/pagar', [LicenciaController::class, 'pagarTarjeta']);

    // Portal público de tickets para clientes (autoservicio por empresa)
    Route::middleware('throttle:portal-publico')->group(function () {
        Route::get('/public/empresa/{slug}', [PublicTicketController::class, 'empresa']);
        Route::post('/public/empresa/{slug}/tickets', [PublicTicketController::class, 'store']);
        Route::get('/public/recursos', [RecursoPlataformaController::class, 'publicIndex']);
    });

    // Documentos de evidencias: acceso mediante URL firmada temporal.
    Route::get('evidencias/{evidencia}/documento', [EvidenciaController::class, 'documento'])
        ->middleware('signed')
        ->name('evidencias.documento');

    // API autenticada sin bloqueo de licencia: permite renovar y cerrar sesión
    Route::middleware(['auth:sanctum', 'dependencia'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('licencias/comprar-mercadopago', [LicenciaController::class, 'comprarLicenciaMercadoPagoToken']);
        Route::post('licencias/{licencia}/comprar-mercadopago', [LicenciaController::class, 'comprarLicenciaMercadoPago']);
        Route::get('licencias/verificar-pago/{paymentId}', [LicenciaController::class, 'verificarPagoMercadoPago']);

        // Checkout Bricks (Payment Brick + Status Screen Brick) coexistiendo con Checkout Pro
        Route::get('pagos/bricks/config', [PagosBricksController::class, 'config']);
        Route::post('pagos/bricks/inicializar', [PagosBricksController::class, 'inicializar'])
            ->middleware('throttle:api-write');
        Route::post('pagos/bricks/procesar', [PagosBricksController::class, 'procesar'])
            ->middleware('throttle:api-write');
        Route::post('pagos/bricks_procesar_pago', [PagosBricksController::class, 'procesar'])
            ->middleware('throttle:api-write');
    });

    // Panel de configuraciones de plataforma (independiente de SuperAdmin y empresas)
    Route::prefix('config-panel')->group(function () {
        Route::get('estado', [ConfigPanelController::class, 'estado']);
        Route::post('login', [ConfigPanelController::class, 'login'])
            ->middleware('throttle:config-panel-auth');

        // Solo accesible con token temporal tras el acceso inicial de un solo uso
        Route::post('completar-registro', [ConfigPanelController::class, 'completarRegistroInicial'])
            ->middleware(['throttle:config-panel-auth', 'config_panel:setup']);

        // Rutas protegidas con sesión definitiva del panel de configuraciones
        Route::middleware('config_panel:session')->group(function () {
            Route::get('me', [ConfigPanelController::class, 'me']);
            Route::post('logout', [ConfigPanelController::class, 'logout']);
            Route::put('cuenta/password', [ConfigPanelController::class, 'cambiarPassword']);
            Route::get('configuracion', [ConfigPanelController::class, 'obtenerConfiguracion']);
            Route::put('pagos', [ConfigPanelController::class, 'guardarPagos']);
            Route::post('pagos/probar', [ConfigPanelController::class, 'probarPagos']);
            Route::put('correo', [ConfigPanelController::class, 'guardarCorreo']);
            Route::post('correo/probar', [ConfigPanelController::class, 'probarCorreo']);
        });
    });

    // Panel de plataforma: solo SUPER_ADMIN
    Route::middleware(['auth:sanctum', 'superadmin'])->prefix('plataforma')->group(function () {
        Route::get('resumen', [PlataformaController::class, 'resumen']);
        Route::get('dependencias', [PlataformaController::class, 'index']);
        Route::get('dependencias/{dependencia}', [PlataformaController::class, 'show']);
        Route::patch('dependencias/{dependencia}/licencia', [PlataformaController::class, 'updateLicencia']);
        Route::patch('dependencias/{dependencia}/estado', [PlataformaController::class, 'toggleActiva']);
        Route::patch('dependencias/{dependencia}/ia', [PlataformaController::class, 'toggleIa']);
        Route::post('ia/habilitar-todos', [PlataformaController::class, 'habilitarIaTodos']);
        Route::delete('dependencias/{dependencia}', [PlataformaController::class, 'destroy']);
        Route::get('pagos', [PlataformaController::class, 'pagos']);
        Route::get('licencias', [PlataformaController::class, 'catalogo']);
        Route::put('licencias/{licencia}', [PlataformaController::class, 'updateCatalogo']);
        Route::get('recursos', [RecursoPlataformaController::class, 'index']);
        Route::post('recursos', [RecursoPlataformaController::class, 'store']);
        Route::put('recursos/{recurso}', [RecursoPlataformaController::class, 'update']);
        Route::delete('recursos/{recurso}', [RecursoPlataformaController::class, 'destroy']);
        Route::get('configuracion-pagos', [ConfiguracionPagosController::class, 'show']);
        Route::put('configuracion-pagos', [ConfiguracionPagosController::class, 'update']);
        Route::post('configuracion-pagos/probar', [ConfiguracionPagosController::class, 'probar']);
    });

    // API autenticada con licencia vigente
    Route::middleware(['auth:sanctum', 'dependencia', 'licencia'])->group(function () {
        Route::apiResource('dependencias', DependenciaController::class)->only(['index', 'show', 'update']);
        Route::get('empresa', [EmpresaController::class, 'show']);
        Route::put('empresa', [EmpresaController::class, 'update']);
        Route::post('empresa/logo', [EmpresaController::class, 'uploadLogo']);
        Route::get('empresa/smtp', [EmpresaController::class, 'getSmtp']);
        Route::put('empresa/smtp', [EmpresaController::class, 'updateSmtp']);
        Route::post('empresa/smtp/probar', [EmpresaController::class, 'probarSmtp']);

        // Las subáreas operativas de una empresa son el recurso `areas`
        Route::apiResource('areas', AreaController::class);
        Route::apiResource('contratos', ContratoController::class);
        Route::apiResource('equipos', EquipoController::class);
        Route::apiResource('usuarios', UsuarioController::class);
        Route::get('tecnicos', [TicketController::class, 'tecnicos']);
        Route::match(['get', 'post'], 'ia', [IaController::class, 'handle']);
        Route::apiResource('tickets', TicketController::class);
        Route::patch('tickets/{ticket}/asignar', [TicketController::class, 'asignar']);
        Route::patch('tickets/{ticket}/contrato', [TicketController::class, 'asignarContrato']);
        Route::post('servicios/importar', [ServicioController::class, 'importar']);
        Route::apiResource('servicios', ServicioController::class);
        Route::patch('servicios/{servicio}/contrato', [ServicioController::class, 'asignarContrato']);
        Route::get('reportes/export', [ReporteController::class, 'export']);
        Route::patch('reportes/{reporte}/contrato', [ReporteController::class, 'asignarContrato']);
        Route::apiResource('reportes', ReporteController::class);
        Route::patch('reportes/{reporte}/conformidad', [ReporteController::class, 'conformidad']);
        Route::get('reportes/{reporte}/pdf', [ReporteController::class, 'pdf']);
        Route::post('reportes/{reporte}/enviar-correo', [ReporteController::class, 'enviarCorreo']);
        Route::apiResource('materiales', MaterialController::class)->parameters(['materiales' => 'material']);
        Route::post('materiales/{material}/entrada', [MaterialController::class, 'entrada']);
        Route::get('materiales/{material}/movimientos', [MaterialController::class, 'movimientos']);
        Route::apiResource('encuestas', EncuestaController::class)->only(['index', 'store', 'show']);
        Route::get('encuestas/reporte/{idReporte}', [EncuestaController::class, 'porReporte']);

        Route::get('history', [HistoryController::class, 'index']);
        Route::apiResource('notificaciones', NotificacionController::class)->only(['index', 'store']);
        Route::patch('notificaciones/{notificacion}/leida', [NotificacionController::class, 'markRead']);
        Route::post('notificaciones/leidas-todas', [NotificacionController::class, 'markAllRead']);
        Route::post('notificaciones/{notificacion}/reenviar', [NotificacionController::class, 'resend']);

        Route::get('dashboard/tickets-por-asignar', [DashboardController::class, 'ticketsPorAsignar']);
        Route::get('dashboard/servicios-proximos', [DashboardController::class, 'serviciosProximos']);
        Route::get('dashboard/actividad-reciente', [DashboardController::class, 'actividadReciente']);
        Route::get('dashboard', [DashboardController::class, 'index']);

        Route::prefix('analytics')->group(function () {
            Route::get('sla', [AnalyticsController::class, 'sla']);
            Route::get('mttr', [AnalyticsController::class, 'mttr']);
            Route::get('horas-hombre', [AnalyticsController::class, 'horasHombre']);
            Route::get('horas-por-tecnico', [AnalyticsController::class, 'horasPorTecnico']);
            Route::get('retrabajos', [AnalyticsController::class, 'retrabajos']);
            Route::get('categoria', [AnalyticsController::class, 'categoria']);
            Route::get('tiempos', [AnalyticsController::class, 'tiempos']);
            Route::get('volumen', [AnalyticsController::class, 'volumen']);
            Route::get('eficacia', [AnalyticsController::class, 'eficacia']);
            Route::get('proactivo-reactivo', [AnalyticsController::class, 'proactivoReactivo']);
            Route::get('conteo', [AnalyticsController::class, 'conteo']);
            Route::get('all', [AnalyticsController::class, 'all']);
        });
    });
}); // v1

