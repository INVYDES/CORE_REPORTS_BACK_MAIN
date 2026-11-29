<?php

namespace Tests\Feature;

use App\Models\ConfiguracionPago;
use App\Models\Dependencia;
use App\Models\Usuario;
use App\Services\MercadoPagoCuentaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConfiguracionPagosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mercadopago.token' => '', 'services.mercadopago.webhook_secret' => '', 'services.mercadopago.public_key' => '']);
    }

    private function superAdmin(): Usuario
    {
        $plataforma = Dependencia::create([
            'nombre' => 'Plataforma', 'tipo_licencia' => 'anual', 'limite_usuarios' => 10,
            'limite_reportes_mensuales' => 999999, 'activa' => true,
        ]);

        return Usuario::create([
            'dependencia_id' => $plataforma->id, 'rol' => Usuario::ROLE_SUPER_ADMIN, 'nombre' => 'Super',
            'apellidos' => 'Admin', 'email' => 'super@plataforma.com', 'password' => 'clave-super-123', 'estado' => true,
        ]);
    }

    private function fakeCuenta(int $id = 123456789, string $email = 'cobros@empresa.com'): void
    {
        Http::fake([
            'api.mercadopago.com/users/me' => Http::response([
                'id' => $id, 'nickname' => 'COBROS_MX', 'email' => $email,
                'first_name' => 'Empresa', 'last_name' => 'Cobros', 'country_id' => 'MX', 'site_id' => 'MLM',
            ]),
        ]);
    }

    public function test_solo_super_admin_ve_la_configuracion(): void
    {
        $dep = Dependencia::create([
            'nombre' => 'Cliente', 'tipo_licencia' => 'mensual', 'limite_usuarios' => 5,
            'limite_reportes_mensuales' => 100, 'activa' => true,
        ]);
        $admin = Usuario::create([
            'dependencia_id' => $dep->id, 'rol' => 1, 'nombre' => 'A', 'apellidos' => 'B',
            'email' => 'admin@cliente.com', 'password' => 'password123', 'estado' => true,
        ]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/plataforma/configuracion-pagos')->assertForbidden();
    }

    public function test_guardar_token_verifica_la_cuenta_y_no_devuelve_secretos(): void
    {
        $this->fakeCuenta();
        $super = $this->superAdmin();

        $res = $this->actingAs($super, 'sanctum')->putJson('/api/v1/plataforma/configuracion-pagos', [
            'ambiente' => 'produccion',
            'pagos_habilitados' => true,
            'produccion' => ['access_token' => 'APP_USR-token-real', 'webhook_secret' => 'secreto-webhook'],
            'password_actual' => 'clave-super-123',
        ])->assertOk();

        $res->assertJsonPath('data.ambientes.produccion.collector_id', '123456789')
            ->assertJsonPath('data.ambientes.produccion.cuenta.email', 'cobros@empresa.com')
            ->assertJsonPath('data.ambientes.produccion.tiene_access_token', true)
            ->assertJsonPath('data.pagos_disponibles', true);
        $this->assertStringNotContainsString('APP_USR-token-real', $res->getContent());
        $this->assertStringNotContainsString('secreto-webhook', $res->getContent());

        // En la base el token queda cifrado.
        $crudo = DB::table('configuracion_pagos')->value('access_token_produccion');
        $this->assertStringNotContainsString('APP_USR-token-real', (string) $crudo);
        $this->assertSame('APP_USR-token-real', ConfiguracionPago::first()->access_token_produccion);
    }

    public function test_guardar_exige_la_contrasena_del_super_admin(): void
    {
        $this->fakeCuenta();

        $this->actingAs($this->superAdmin(), 'sanctum')->putJson('/api/v1/plataforma/configuracion-pagos', [
            'ambiente' => 'produccion',
            'pagos_habilitados' => true,
            'produccion' => ['access_token' => 'APP_USR-token-real'],
            'password_actual' => 'incorrecta',
        ])->assertStatus(422)->assertJsonValidationErrors('password_actual');

        $this->assertSame(0, ConfiguracionPago::count());
    }

    public function test_token_rechazado_por_mercado_pago_no_se_guarda(): void
    {
        Http::fake(['api.mercadopago.com/users/me' => Http::response(['message' => 'invalid_token'], 401)]);

        $this->actingAs($this->superAdmin(), 'sanctum')->putJson('/api/v1/plataforma/configuracion-pagos', [
            'ambiente' => 'produccion',
            'pagos_habilitados' => true,
            'produccion' => ['access_token' => 'APP_USR-malo'],
            'password_actual' => 'clave-super-123',
        ])->assertStatus(422)->assertJsonValidationErrors('produccion.access_token');
    }

    public function test_no_se_habilitan_pagos_sin_token(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')->putJson('/api/v1/plataforma/configuracion-pagos', [
            'ambiente' => 'pruebas',
            'pagos_habilitados' => true,
            'password_actual' => 'clave-super-123',
        ])->assertStatus(422);
    }

    public function test_el_cobro_usa_el_token_del_ambiente_activo(): void
    {
        ConfiguracionPago::create([
            'ambiente' => 'pruebas',
            'pagos_habilitados' => true,
            'access_token_produccion' => 'APP_USR-prod',
            'access_token_pruebas' => 'TEST-pruebas',
            'collector_id_pruebas' => '555',
        ]);
        $cuenta = app(MercadoPagoCuentaService::class);
        $cuenta->olvidar();

        $this->assertSame('TEST-pruebas', $cuenta->token());
        $this->assertSame('555', $cuenta->collectorId());
        $this->assertTrue($cuenta->esCuentaPropia(555));
        $this->assertFalse($cuenta->esCuentaPropia(999));
    }

    public function test_pagos_deshabilitados_bloquean_el_checkout(): void
    {
        ConfiguracionPago::create([
            'ambiente' => 'produccion', 'pagos_habilitados' => false, 'access_token_produccion' => 'APP_USR-prod',
        ]);
        app(MercadoPagoCuentaService::class)->olvidar();

        $dep = Dependencia::create([
            'nombre' => 'Cliente', 'tipo_licencia' => 'trial', 'limite_usuarios' => 2,
            'limite_reportes_mensuales' => 100, 'activa' => true,
        ]);
        $admin = Usuario::create([
            'dependencia_id' => $dep->id, 'rol' => 2, 'nombre' => 'A', 'apellidos' => 'B',
            'email' => 'admin@cliente.com', 'password' => 'password123', 'estado' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/licencias/2/comprar-mercadopago')
            ->assertStatus(503);
    }

    public function test_sin_configuracion_usa_el_env_como_respaldo(): void
    {
        config(['services.mercadopago.token' => 'APP_USR-del-env']);
        $cuenta = app(MercadoPagoCuentaService::class);
        $cuenta->olvidar();

        $this->assertSame('APP_USR-del-env', $cuenta->token());
        $this->assertTrue($cuenta->habilitado());
    }

    public function test_probar_muestra_la_cuenta_que_recibe_el_dinero(): void
    {
        $this->fakeCuenta(777, 'dueno@empresa.com');
        config(['services.mercadopago.token' => 'APP_USR-del-env']);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/v1/plataforma/configuracion-pagos/probar')
            ->assertOk()
            ->assertJsonPath('data.cuenta.id', '777')
            ->assertJsonPath('data.cuenta.email', 'dueno@empresa.com')
            ->assertJsonPath('data.origen', 'env');
    }
}
