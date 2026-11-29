<?php

namespace Tests\Feature;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Models\PagoLicencia;
use App\Models\Usuario;
use App\Services\CorreoAutomatizadoService;
use App\Services\LicenciaService;
use App\Services\MercadoPagoBricksService;
use App\Support\PagoReferencia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use MercadoPago\Client\Common\RequestOptions;
use Tests\TestCase;

class CheckoutBricksTest extends TestCase
{
    use RefreshDatabase;

    public function test_pago_referencia_parsea_formato_bricks_y_legado(): void
    {
        $bricks = PagoReferencia::parsear('dep_12_plan_4_anual');
        $this->assertSame(['dependencia' => 12, 'licencia' => 4, 'periodo' => 'anual'], $bricks);
        $this->assertTrue(PagoReferencia::perteneceA('dep_12_plan_4_anual', 12));
        $this->assertFalse(PagoReferencia::perteneceA('dep_12_plan_4_anual', 99));

        $legacy = PagoReferencia::parsear('CS-4-12');
        $this->assertSame(['licencia' => 4, 'dependencia' => 12], $legacy);
    }

    public function test_config_expone_bandera_use_checkout_bricks(): void
    {
        [$dep, $admin] = $this->crearAdminEmpresa();

        config([
            'services.mercadopago.use_checkout_bricks' => false,
            'services.mercadopago.token' => 'TEST-token-123',
            'services.mercadopago.public_key' => 'TEST-pub-123',
        ]);

        $this->actingAs($admin)
            ->getJson('/api/v1/pagos/bricks/config')
            ->assertOk()
            ->assertJsonPath('data.use_checkout_bricks', false)
            ->assertJsonPath('data.bricks_disponible', false);

        config(['services.mercadopago.use_checkout_bricks' => true]);

        $this->actingAs($admin)
            ->getJson('/api/v1/pagos/bricks/config')
            ->assertOk()
            ->assertJsonPath('data.use_checkout_bricks', true)
            ->assertJsonPath('data.bricks_disponible', true)
            ->assertJsonPath('data.public_key', 'TEST-pub-123');
    }

    public function test_procesar_pago_ignora_monto_del_cliente_usa_precio_bd_y_envia_idempotency_key(): void
    {
        [$dep, $admin] = $this->crearAdminEmpresa();
        $plan = Licencia::create([
            'nombre' => '5 usuarios - Anual',
            'codigo' => 'plan_5_anual',
            'tipo' => 'anual',
            'max_usuarios' => 5,
            'max_admins' => 1,
            'max_reportes_mensuales' => 999999,
            'precio' => 849,
            'precio_anual' => 9339,
            'dias_prueba' => 30,
            'activo' => true,
        ]);

        config([
            'services.mercadopago.use_checkout_bricks' => true,
            'services.mercadopago.token' => 'TEST-token-123',
            'services.mercadopago.public_key' => 'TEST-pub-123',
        ]);

        $capturadoPayload = null;
        $capturadoHeaders = null;

        $mockService = new class(app(LicenciaService::class), app(CorreoAutomatizadoService::class), $capturadoPayload, $capturadoHeaders) extends MercadoPagoBricksService
        {
            public function __construct(
                LicenciaService $l,
                CorreoAutomatizadoService $c,
                private mixed &$payloadRef,
                private mixed &$headersRef,
            ) {
                parent::__construct($l, $c);
            }

            protected function crearPagoEnMercadoPago(array $payload, RequestOptions $requestOptions): object
            {
                $this->payloadRef = $payload;
                $this->headersRef = $requestOptions->getCustomHeaders();

                return (object) [
                    'id' => 99887766,
                    'status' => 'approved',
                    'status_detail' => 'accredited',
                    'transaction_details' => (object) ['external_resource_url' => null],
                ];
            }
        };

        $this->app->instance(MercadoPagoBricksService::class, $mockService);

        $this->actingAs($admin)
            ->postJson('/api/v1/pagos/bricks/procesar', [
                'plan_id' => $plan->id,
                'periodo' => 'anual',
                'dependencia_id' => $dep->id,
                'idempotency_key' => 'intento-unico-abc123',
                'formData' => [
                    'transaction_amount' => 1.00, // intento manipulado: debe ignorarse
                    'token' => 'card_tok_xyz',
                    'payment_method_id' => 'visa',
                    'installments' => 1,
                    'payer' => ['email' => 'cliente@empresa.mx'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_id', '99887766')
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.monto', 9339)
            ->assertJsonPath('data.licencia_activada', true);

        $this->assertSame(9339.0, (float) $capturadoPayload['transaction_amount']);
        $this->assertSame("dep_{$dep->id}_plan_{$plan->id}_anual", $capturadoPayload['external_reference']);
        $this->assertContains('x-idempotency-key: intento-unico-abc123', $capturadoHeaders);

        $dep->refresh();
        $this->assertSame('anual', $dep->tipo_licencia);
        $this->assertSame(5, $dep->limite_usuarios);
        $this->assertNotNull($dep->fecha_expiracion);

        $pago = PagoLicencia::where('payment_id', '99887766')->first();
        $this->assertNotNull($pago);
        $this->assertSame('aprobado', $pago->estado);
        $this->assertNotNull($pago->procesado_en);
    }

    public function test_rechaza_dependencia_id_de_otra_empresa(): void
    {
        [$dep, $admin] = $this->crearAdminEmpresa();

        config([
            'services.mercadopago.use_checkout_bricks' => true,
            'services.mercadopago.token' => 'TEST-token-123',
            'services.mercadopago.public_key' => 'TEST-pub-123',
        ]);

        $this->actingAs($admin)
            ->postJson('/api/v1/pagos/bricks/procesar', [
                'plan_id' => 2,
                'periodo' => 'mensual',
                'dependencia_id' => $dep->id + 999,
                'formData' => [
                    'payment_method_id' => 'oxxo',
                    'payer' => ['email' => 'cliente@empresa.mx'],
                ],
            ])
            ->assertStatus(403);
    }

    /**
     * @return array{0: Dependencia, 1: Usuario}
     */
    private function crearAdminEmpresa(): array
    {
        $dep = Dependencia::create([
            'nombre' => 'Empresa Bricks SA',
            'tipo_licencia' => 'trial',
            'limite_usuarios' => 2,
            'limite_reportes_mensuales' => 999999,
            'correo_contacto' => 'contacto@empresa.mx',
            'activa' => true,
        ]);

        $admin = Usuario::create([
            'dependencia_id' => $dep->id,
            'nombre' => 'Admin',
            'apellidos' => 'Prueba',
            'email' => 'admin.bricks@empresa.mx',
            'password' => Hash::make('Secret123!'),
            'rol' => Usuario::ROLE_ADMIN_TEC,
            'estado' => true,
            'email_verified_at' => now(),
        ]);

        return [$dep, $admin];
    }
}

