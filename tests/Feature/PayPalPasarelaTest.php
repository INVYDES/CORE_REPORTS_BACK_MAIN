<?php

namespace Tests\Feature;

use App\Models\ConfiguracionPago;
use App\Models\Dependencia;
use App\Models\PagoLicencia;
use App\Models\Usuario;
use App\Services\MercadoPagoCuentaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayPalPasarelaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mercadopago.token' => '', 'services.mercadopago.webhook_secret' => '', 'services.mercadopago.public_key' => '']);
    }

    private function configurarPayPal(bool $mercadoPago = false): void
    {
        ConfiguracionPago::create([
            'ambiente' => 'pruebas',
            'pagos_habilitados' => $mercadoPago,
            'access_token_pruebas' => $mercadoPago ? 'TEST-mp' : null,
            'paypal_habilitado' => true,
            'paypal_client_id_pruebas' => 'client-id-sandbox',
            'paypal_secret_pruebas' => 'secret-sandbox',
        ]);
        app(MercadoPagoCuentaService::class)->olvidar();
    }

    private function fakePayPal(string $estadoCaptura = 'COMPLETED', string $montoCapturado = '399.00'): void
    {
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'A21-token', 'expires_in' => 32400]),
            'api-m.sandbox.paypal.com/v2/checkout/orders/*/capture' => Http::response([
                'id' => 'ORDEN123',
                'status' => $estadoCaptura,
                'purchase_units' => [[
                    'payments' => ['captures' => [[
                        'id' => 'CAPTURA999',
                        'status' => $estadoCaptura,
                        'amount' => ['currency_code' => 'MXN', 'value' => $montoCapturado],
                    ]]],
                ]],
            ]),
            'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
                'id' => 'ORDEN123',
                'status' => 'PAYER_ACTION_REQUIRED',
                'purchase_units' => [['payee' => ['email_address' => 'ventas@empresa.com', 'merchant_id' => 'MERCH42']]],
                'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDEN123']],
            ], 201),
        ]);
    }

    private function adminEmpresa(): Usuario
    {
        $dep = Dependencia::create([
            'nombre' => 'Empresa PayPal', 'tipo_licencia' => 'trial', 'limite_usuarios' => 2,
            'limite_reportes_mensuales' => 100, 'activa' => true,
        ]);

        return Usuario::create([
            'dependencia_id' => $dep->id, 'rol' => 2, 'nombre' => 'Ana', 'apellidos' => 'Paypal',
            'email' => 'ana@empresa.com', 'password' => 'password123', 'estado' => true,
        ]);
    }

    public function test_lista_solo_las_pasarelas_habilitadas(): void
    {
        $this->configurarPayPal(mercadoPago: false);

        $this->getJson('/api/v1/licencias/pasarelas')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.codigo', 'paypal');
    }

    public function test_comprar_con_paypal_devuelve_el_enlace_de_paypal(): void
    {
        $this->configurarPayPal();
        $this->fakePayPal();
        $admin = $this->adminEmpresa();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/licencias/2/comprar-mercadopago', ['pasarela' => 'paypal'])
            ->assertOk()
            ->assertJsonPath('pasarela', 'paypal')
            ->assertJsonPath('init_point', 'https://www.sandbox.paypal.com/checkoutnow?token=ORDEN123');

        $pago = PagoLicencia::first();
        $this->assertSame('paypal', $pago->metodo);
        $this->assertSame('ORDEN123', $pago->preferencia_id);
        $this->assertSame('pendiente', $pago->estado);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/v2/checkout/orders')
            && $r['purchase_units'][0]['amount']['value'] === '399.00'
            && $r['purchase_units'][0]['amount']['currency_code'] === 'MXN');
    }

    public function test_pasarela_no_habilitada_se_rechaza(): void
    {
        $this->configurarPayPal(mercadoPago: false);
        $admin = $this->adminEmpresa();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/licencias/2/comprar-mercadopago', ['pasarela' => 'mercadopago'])
            ->assertStatus(503);
    }

    public function test_capturar_activa_la_licencia_una_sola_vez(): void
    {
        $this->configurarPayPal();
        $this->fakePayPal();
        $admin = $this->adminEmpresa();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/licencias/2/comprar-mercadopago', ['pasarela' => 'paypal']);
        auth()->forgetGuards();

        // Sin sesión: así regresa el cliente desde PayPal.
        $this->postJson('/api/v1/licencias/paypal/capturar', ['order_id' => 'ORDEN123'])
            ->assertOk()->assertJsonPath('data.status', 'aprobado');
        $this->postJson('/api/v1/licencias/paypal/capturar', ['order_id' => 'ORDEN123'])
            ->assertOk()->assertJsonPath('data.status', 'aprobado');

        $dep = $admin->dependencia->fresh();
        $this->assertSame('mensual', $dep->tipo_licencia);
        $this->assertSame(5, (int) $dep->limite_usuarios);

        $pago = PagoLicencia::first();
        $this->assertSame('aprobado', $pago->estado);
        $this->assertSame('CAPTURA999', $pago->payment_id);
        $this->assertNotNull($pago->procesado_en);
        $this->assertSame(1, PagoLicencia::count());
    }

    public function test_capturar_con_monto_distinto_no_activa(): void
    {
        $this->configurarPayPal();
        $this->fakePayPal(montoCapturado: '1.00');
        $admin = $this->adminEmpresa();
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/licencias/2/comprar-mercadopago', ['pasarela' => 'paypal']);

        $this->postJson('/api/v1/licencias/paypal/capturar', ['order_id' => 'ORDEN123'])->assertStatus(422);

        $this->assertSame('trial', $admin->dependencia->fresh()->tipo_licencia);
        $this->assertNull(PagoLicencia::first()->procesado_en);
    }

    public function test_capturar_orden_desconocida_responde_404(): void
    {
        $this->configurarPayPal();
        $this->fakePayPal();

        $this->postJson('/api/v1/licencias/paypal/capturar', ['order_id' => 'NO-EXISTE'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_registro_con_paypal_redirige_a_paypal(): void
    {
        $this->configurarPayPal(mercadoPago: true);
        $this->fakePayPal();

        $this->postJson('/api/v1/public/register-compania', [
            'companyName' => 'Empresa Nueva', 'email' => 'nuevo@empresa.com', 'password' => 'password123',
            'firstName' => 'Nuevo', 'lastNamePaternal' => 'Admin', 'licenciaId' => 2, 'pasarela' => 'paypal',
        ])
            ->assertCreated()
            ->assertJsonPath('pago.pasarela', 'paypal')
            ->assertJsonPath('pago.init_point', 'https://www.sandbox.paypal.com/checkoutnow?token=ORDEN123');
    }

    public function test_panel_guarda_paypal_y_muestra_la_cuenta_que_recibe(): void
    {
        $this->fakePayPal();
        $plataforma = Dependencia::create([
            'nombre' => 'Plataforma', 'tipo_licencia' => 'anual', 'limite_usuarios' => 10,
            'limite_reportes_mensuales' => 999999, 'activa' => true,
        ]);
        $super = Usuario::create([
            'dependencia_id' => $plataforma->id, 'rol' => Usuario::ROLE_SUPER_ADMIN, 'nombre' => 'Super',
            'apellidos' => 'Admin', 'email' => 'super@plataforma.com', 'password' => 'clave-super-123', 'estado' => true,
        ]);

        $res = $this->actingAs($super, 'sanctum')->putJson('/api/v1/plataforma/configuracion-pagos', [
            'ambiente' => 'pruebas',
            'pagos_habilitados' => false,
            'paypal_habilitado' => true,
            'paypal' => ['pruebas' => ['client_id' => 'client-id-sandbox-123456', 'secret' => 'secret-sandbox']],
            'password_actual' => 'clave-super-123',
        ])->assertOk();

        $res->assertJsonPath('data.paypal.disponible', true)
            ->assertJsonPath('data.paypal.ambientes.pruebas.cuenta.email', 'ventas@empresa.com')
            ->assertJsonPath('data.paypal.ambientes.pruebas.client_id_final', '…123456');
        $this->assertStringNotContainsString('secret-sandbox', $res->getContent());
        $this->assertStringNotContainsString('secret-sandbox', (string) DB::table('configuracion_pagos')->value('paypal_secret_pruebas'));
    }
}
