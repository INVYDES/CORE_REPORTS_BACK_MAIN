<?php

namespace Tests\Feature;

use App\Models\ConfiguracionPlataforma;
use App\Services\PlataformaConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConfigPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_flujo_completo_de_usuario_de_un_solo_uso_y_creacion_definitiva(): void
    {
        // 1. Estado inicial: requiere configuración inicial
        $this->getJson('/api/v1/config-panel/estado')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'requiere_configuracion_inicial' => true,
                'usuario_inicial_disponible' => true,
            ]);

        // 2. Login con credenciales iniciales de un solo uso
        $loginInicial = $this->postJson('/api/v1/config-panel/login', [
            'usuario' => config('config_panel.setup_user'),
            'password' => config('config_panel.setup_password'),
        ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'requiere_cambio_inicial' => true,
            ]);

        $setupToken = $loginInicial->json('setup_token');
        $this->assertNotEmpty($setupToken);

        // 3. El setup_token NO puede acceder a las configuraciones
        $this->withHeader('X-Config-Token', $setupToken)
            ->getJson('/api/v1/config-panel/configuracion')
            ->assertStatus(401);

        // 4. Completar registro creando usuario y contraseña definitivos
        $registro = $this->withHeader('X-Config-Token', $setupToken)
            ->postJson('/api/v1/config-panel/completar-registro', [
                'usuario' => 'admin.config',
                'nombre' => 'Responsable Plataforma',
                'password' => 'ClaveSegura#2026',
                'password_confirmation' => 'ClaveSegura#2026',
            ])
            ->assertCreated()
            ->assertJson([
                'success' => true,
                'usuario' => [
                    'usuario' => 'admin.config',
                    'nombre' => 'Responsable Plataforma',
                ],
            ]);

        $sessionToken = $registro->json('token');
        $this->assertNotEmpty($sessionToken);

        // 5. El estado ahora indica que ya no requiere configuración inicial
        $this->getJson('/api/v1/config-panel/estado')
            ->assertOk()
            ->assertJson([
                'requiere_configuracion_inicial' => false,
            ]);

        // 6. El usuario temporal de 1 solo uso ya NO funciona nunca más
        $this->postJson('/api/v1/config-panel/login', [
            'usuario' => config('config_panel.setup_user'),
            'password' => config('config_panel.setup_password'),
        ])->assertStatus(401);

        // 7. El usuario definitivo puede iniciar sesión normalmente
        $this->postJson('/api/v1/config-panel/login', [
            'usuario' => 'admin.config',
            'password' => 'ClaveSegura#2026',
        ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'requiere_cambio_inicial' => false,
            ]);

        // 8. Con sessionToken accede a configuraciones
        $this->withHeader('X-Config-Token', $sessionToken)
            ->getJson('/api/v1/config-panel/configuracion')
            ->assertOk()
            ->assertJsonStructure([
                'success',
                'data' => ['pagos', 'correo'],
            ]);
    }

    public function test_guardar_pagos_y_correo_cifrados_y_aplicar_en_runtime(): void
    {
        $token = $this->autenticarAdminDefinitivo();

        // Guardar Mercado Pago
        $this->withHeader('X-Config-Token', $token)
            ->putJson('/api/v1/config-panel/pagos', [
                'mercadopago_activo' => true,
                'mercadopago_modo' => 'produccion',
                'mercadopago_public_key' => 'APP_USR-public-1234',
                'mercadopago_access_token' => 'APP_USR-secret-token-9876',
                'mercadopago_webhook_secret' => 'whsec-mi-secreto-5555',
            ])
            ->assertOk()
            ->assertJsonPath('data.pagos.mercadopago_activo', true)
            ->assertJsonPath('data.pagos.has_access_token', true)
            ->assertJsonPath('data.pagos.has_webhook_secret', true)
            ->assertJsonPath('data.pagos.origen_activo', 'db');

        // Verificar que en BD el token está cifrado (no en texto plano)
        $filaToken = ConfiguracionPlataforma::where('clave', 'mercadopago_access_token')->firstOrFail();
        $this->assertTrue($filaToken->cifrado);
        $this->assertNotSame('APP_USR-secret-token-9876', $filaToken->valor);

        // Guardar Correo SMTP y reglas
        $this->withHeader('X-Config-Token', $token)
            ->putJson('/api/v1/config-panel/correo', [
                'mail_activo' => true,
                'mail_host' => 'smtp.ionos.mx',
                'mail_port' => 587,
                'mail_encryption' => 'tls',
                'mail_username' => 'soporte@corion.mx',
                'mail_password' => 'SmtpPass!2026',
                'mail_from_address' => 'soporte@corion.mx',
                'mail_from_name' => 'CoreReports Pagos',
                'correo_verificacion_obligatoria' => true,
                'correo_tipos_habilitados' => ['verificacion', 'pago', 'licencia'],
                'correo_codigo_expiracion_minutos' => 15,
                'correo_reenvio_segundos' => 45,
                'correo_max_intentos_codigo' => 4,
            ])
            ->assertOk()
            ->assertJsonPath('data.correo.mail_activo', true)
            ->assertJsonPath('data.correo.has_mail_password', true)
            ->assertJsonPath('data.correo.origen_activo', 'db');

        // Reaplicar en runtime y comprobar que config() toma los valores de BD
        app(PlataformaConfigService::class)->aplicarEnRuntime();

        $this->assertSame('APP_USR-secret-token-9876', config('services.mercadopago.token'));
        $this->assertSame('whsec-mi-secreto-5555', config('services.mercadopago.webhook_secret'));
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.ionos.mx', config('mail.mailers.smtp.host'));
        $this->assertSame(587, config('mail.mailers.smtp.port'));
        $this->assertSame('SmtpPass!2026', config('mail.mailers.smtp.password'));
        $this->assertSame('soporte@corion.mx', config('mail.from.address'));
        $this->assertSame(['verificacion', 'pago', 'licencia'], config('correo.tipos_habilitados'));
        $this->assertSame(15, config('correo.codigo_expiracion_minutos'));
    }

    public function test_probar_conexion_mercado_pago_mock(): void
    {
        $token = $this->autenticarAdminDefinitivo();

        Http::fake([
            'https://api.mercadopago.com/users/me' => Http::response([
                'id' => 123456,
                'nickname' => 'CORION_MP',
                'email' => 'pagos@corion.mx',
                'site_id' => 'MLM',
            ], 200),
        ]);

        $this->withHeader('X-Config-Token', $token)
            ->postJson('/api/v1/config-panel/pagos/probar', [
                'mercadopago_access_token' => 'APP_USR-test-token-ok',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('cuenta.nickname', 'CORION_MP')
            ->assertJsonPath('cuenta.site_id', 'MLM');
    }

    private function autenticarAdminDefinitivo(): string
    {
        $setupToken = $this->postJson('/api/v1/config-panel/login', [
            'usuario' => config('config_panel.setup_user'),
            'password' => config('config_panel.setup_password'),
        ])->json('setup_token');

        return (string) $this->withHeader('X-Config-Token', $setupToken)
            ->postJson('/api/v1/config-panel/completar-registro', [
                'usuario' => 'admin.config',
                'nombre' => 'Admin Config',
                'password' => 'ClaveSegura#2026',
                'password_confirmation' => 'ClaveSegura#2026',
            ])->json('token');
    }
}

