<?php

namespace Tests\Feature;

use App\Models\Dependencia;
use App\Models\Usuario;
use App\Services\LicenciaService;
use App\Services\MercadoPagoCheckoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class CheckoutMercadoPagoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Sin depender del .env local: los pagos se consideran configurados.
        config(['services.mercadopago.token' => 'TEST-token-de-prueba', 'services.mercadopago.public_key' => '']);
    }

    private function dependencia(): Dependencia
    {
        return Dependencia::create([
            'nombre' => 'Empresa Checkout',
            'tipo_licencia' => 'trial',
            'fecha_expiracion' => null,
            'limite_usuarios' => 2,
            'limite_reportes_mensuales' => 100,
            'activa' => true,
        ]);
    }

    public function test_el_checkout_solo_acepta_tarjeta_de_credito_o_debito(): void
    {
        $licencia = app(LicenciaService::class)->catalogoFallback()[2];

        $peticion = app(MercadoPagoCheckoutService::class)
            ->peticion($this->dependencia(), $licencia, 'Ana', 'ana@empresa.com');

        $excluidos = array_column($peticion['payment_methods']['excluded_payment_types'], 'id');
        $this->assertEqualsCanonicalizing(['ticket', 'atm', 'bank_transfer'], $excluidos);
        $this->assertNotContains('credit_card', $excluidos);
        $this->assertNotContains('debit_card', $excluidos);
        $this->assertTrue($peticion['binary_mode']);
        $this->assertSame(399.0, $peticion['items'][0]['unit_price']);
    }

    public function test_el_precio_anual_usa_precio_anual(): void
    {
        $anual = app(LicenciaService::class)->catalogoFallback()[3];

        $peticion = app(MercadoPagoCheckoutService::class)
            ->peticion($this->dependencia(), $anual, 'Ana', 'ana@empresa.com');

        $this->assertSame(3990.0, $peticion['items'][0]['unit_price']);
    }

    public function test_cambiar_a_plan_de_pago_devuelve_el_link_de_cobro(): void
    {
        $dep = $this->dependencia();
        $admin = Usuario::create([
            'dependencia_id' => $dep->id, 'rol' => 2, 'nombre' => 'Admin', 'apellidos' => 'Pago',
            'email' => 'admin@checkout.com', 'password' => 'password123', 'estado' => true,
        ]);

        $this->mock(MercadoPagoCheckoutService::class, function (MockInterface $mock) {
            $mock->shouldReceive('crearPreferencia')->once()
                ->andReturn(['init_point' => 'https://mp.test/checkout', 'preference_id' => 'pref-1']);
        });

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/licencias/2/comprar-mercadopago')
            ->assertOk()
            ->assertJsonPath('init_point', 'https://mp.test/checkout')
            ->assertJsonPath('pasarela', 'mercadopago');
    }

    public function test_registro_con_plan_de_pago_devuelve_el_checkout(): void
    {
        $this->mock(MercadoPagoCheckoutService::class, function (MockInterface $mock) {
            $mock->shouldReceive('crearPreferencia')->once()
                ->andReturn(['init_point' => 'https://mp.test/registro', 'preference_id' => 'pref-2']);
        });

        $this->postJson('/api/v1/public/register-compania', [
            'companyName' => 'Empresa Nueva',
            'email' => 'nuevo@empresa.com',
            'password' => 'password123',
            'firstName' => 'Nuevo',
            'lastNamePaternal' => 'Admin',
            'licenciaId' => 2,
        ])
            ->assertCreated()
            ->assertJsonPath('requiere_pago', true)
            ->assertJsonPath('pago.init_point', 'https://mp.test/registro');
    }

    public function test_registro_sigue_si_mercado_pago_falla(): void
    {
        $this->mock(MercadoPagoCheckoutService::class, function (MockInterface $mock) {
            $mock->shouldReceive('crearPreferencia')->once()->andThrow(new \RuntimeException('caido'));
        });

        $this->postJson('/api/v1/public/register-compania', [
            'companyName' => 'Empresa Sin Pago',
            'email' => 'sinpago@empresa.com',
            'password' => 'password123',
            'firstName' => 'Sin',
            'lastNamePaternal' => 'Pago',
            'licenciaId' => 2,
        ])
            ->assertCreated()
            ->assertJsonPath('requiere_pago', true)
            ->assertJsonPath('pago', null);
    }

    public function test_registro_con_plan_gratis_no_crea_checkout(): void
    {
        $this->mock(MercadoPagoCheckoutService::class, function (MockInterface $mock) {
            $mock->shouldNotReceive('crearPreferencia');
        });

        $this->postJson('/api/v1/public/register-compania', [
            'companyName' => 'Empresa Gratis',
            'email' => 'gratis@empresa.com',
            'password' => 'password123',
            'firstName' => 'Gratis',
            'lastNamePaternal' => 'Admin',
            'licenciaId' => 1,
        ])
            ->assertCreated()
            ->assertJsonPath('requiere_pago', false);
    }
}
