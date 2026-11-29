<?php

namespace Tests\Feature;

use App\Models\Dependencia;
use App\Models\Usuario;
use App\Services\LicenciaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reparto de usuarios por plan:
 * Gratis 2 = 1 admin + 1 técnico · 5 = 1 + 4 · 10 = 2 + 8 · 30 = 5 + 25.
 */
class LimiteAdminsPlanTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function empresa(int $limiteUsuarios, ?int $limiteAdmins = null): Dependencia
    {
        return Dependencia::create([
            'nombre' => 'Empresa '.$limiteUsuarios,
            'tipo_licencia' => 'mensual',
            'fecha_expiracion' => now()->addDays(30),
            'limite_usuarios' => $limiteUsuarios,
            'limite_admins' => $limiteAdmins,
            'limite_reportes_mensuales' => 999999,
            'activa' => true,
        ]);
    }

    private function usuario(Dependencia $dep, int $rol): Usuario
    {
        $this->n++;

        return Usuario::create([
            'dependencia_id' => $dep->id, 'rol' => $rol, 'nombre' => 'U', 'apellidos' => (string) $this->n,
            'email' => "u{$this->n}@empresa.com", 'password' => 'password123', 'estado' => true,
        ]);
    }

    private function alta(Usuario $admin, int $rol)
    {
        $this->n++;

        return $this->actingAs($admin, 'sanctum')->postJson('/api/v1/usuarios', [
            'nombre' => 'Nuevo', 'apellidos' => (string) $this->n,
            'email' => "nuevo{$this->n}@empresa.com", 'password' => 'password123', 'rol' => $rol,
        ]);
    }

    public function test_reparto_por_tamano_de_plan(): void
    {
        $this->assertSame(1, LicenciaService::adminsParaUsuarios(2));
        $this->assertSame(1, LicenciaService::adminsParaUsuarios(5));
        $this->assertSame(1, LicenciaService::adminsParaUsuarios(10));
        $this->assertSame(1, LicenciaService::adminsParaUsuarios(30));
    }

    public function test_plan_trial_siempre_limita_a_2_tecnicos_incluso_con_limite_antiguo_en_bd(): void
    {
        $dep = Dependencia::create([
            'nombre' => 'Empresa Trial Antigua',
            'tipo_licencia' => 'trial',
            'fecha_expiracion' => '2028-05-20',
            'limite_usuarios' => 10,
            'limite_admins' => 1,
            'limite_reportes_mensuales' => 100,
            'activa' => true,
        ]);
        $admin = $this->usuario($dep, Usuario::ROLE_ADMIN_TEC);

        $this->assertSame(2, app(LicenciaService::class)->limiteTecnicos($dep));

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/empresa')
            ->assertOk()
            ->assertJsonPath('limiteUsuarios', 2)
            ->assertJsonPath('limite_usuarios', 2);

        $this->alta($admin, Usuario::ROLE_TECNICO)->assertCreated();
        $this->alta($admin, Usuario::ROLE_TECNICO)->assertCreated();
        $this->alta($admin, Usuario::ROLE_TECNICO)->assertStatus(422);
    }

    public function test_catalogo_expone_admins_por_plan(): void
    {
        $planes = collect($this->getJson('/api/v1/licencias/disponibles')->assertOk()->json('data'))
            ->mapWithKeys(fn ($p) => [$p['id'] => [$p['precio'], $p['precio_anual'], $p['max_usuarios'], $p['max_admins']]]);

        $this->assertEquals([0, null, 2, 1], $planes[1]);
        $this->assertEquals([849, null, 5, 1], $planes[2]);
        $this->assertEquals([849, 9339, 5, 1], $planes[3]);
        $this->assertEquals([1499, null, 10, 1], $planes[4]);
        $this->assertEquals([1499, 16489, 10, 1], $planes[5]);
        $this->assertEquals([4050, null, 30, 1], $planes[6]);
        $this->assertEquals([4050, 44550, 30, 1], $planes[7]);
    }

    public function test_plan_libre_permite_1_admin_y_2_tecnicos_sin_contar_al_admin(): void
    {
        $dep = $this->empresa(2);
        $admin = $this->usuario($dep, Usuario::ROLE_ADMIN_COM);

        $this->alta($admin, Usuario::ROLE_ADMIN_TEC)
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '1 administrador'));

        // El admin no cuenta: entran 2 técnicos completos.
        foreach (range(1, 2) as $_) {
            $this->alta($admin, Usuario::ROLE_TECNICO)->assertCreated();
        }
        $this->alta($admin, Usuario::ROLE_TECNICO)->assertStatus(422);
    }

    public function test_plan_de_5_usuarios_permite_1_admin_y_5_tecnicos(): void
    {
        $dep = $this->empresa(5);
        $admin = $this->usuario($dep, Usuario::ROLE_ADMIN_COM);

        $this->alta($admin, Usuario::ROLE_ADMIN_TEC)
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '1 administrador'));

        // El admin no cuenta como técnico: entran los 5 técnicos completos.
        foreach (range(1, 5) as $_) {
            $this->alta($admin, Usuario::ROLE_TECNICO)->assertCreated();
        }
        $this->alta($admin, Usuario::ROLE_TECNICO)->assertStatus(422);
    }

    public function test_plan_de_10_usuarios_permite_1_admin_y_10_tecnicos(): void
    {
        $dep = $this->empresa(10);
        $admin = $this->usuario($dep, Usuario::ROLE_ADMIN_COM);

        $this->alta($admin, Usuario::ROLE_ADMIN_TEC)->assertStatus(422);

        foreach (range(1, 10) as $_) {
            $this->alta($admin, Usuario::ROLE_TECNICO)->assertCreated();
        }
        $this->alta($admin, Usuario::ROLE_TECNICO)->assertStatus(422);
    }

    public function test_no_se_puede_ascender_a_admin_por_encima_del_limite(): void
    {
        $dep = $this->empresa(5);
        $admin = $this->usuario($dep, Usuario::ROLE_ADMIN_COM);
        $tecnico = $this->usuario($dep, Usuario::ROLE_TECNICO);

        // Sin verificación de 2 pasos se rechaza
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/usuarios/{$tecnico->id}", ['rol' => Usuario::ROLE_ADMIN_TEC])
            ->assertStatus(422)
            ->assertJsonPath('requiere_transferencia_admin', true);

        $this->assertSame(Usuario::ROLE_TECNICO, (int) $tecnico->fresh()->rol);

        // Con contraseña incorrecta se rechaza
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/usuarios/{$tecnico->id}", [
                'rol' => Usuario::ROLE_ADMIN_TEC,
                'confirmar_cambio_admin' => true,
                'password_admin' => 'incorrecta',
            ])
            ->assertStatus(422);

        $this->assertSame(Usuario::ROLE_TECNICO, (int) $tecnico->fresh()->rol);

        // Con verificación de 2 pasos válida: técnico pasa a Coordinador (1) y admin anterior pasa a Técnico (3)
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/usuarios/{$tecnico->id}", [
                'rol' => Usuario::ROLE_ADMIN_TEC,
                'confirmar_cambio_admin' => true,
                'password_admin' => 'password123',
            ])
            ->assertOk()
            ->assertJsonPath('transferencia_admin', true);

        $this->assertSame(Usuario::ROLE_ADMIN_TEC, (int) $tecnico->fresh()->rol);
        $this->assertSame(Usuario::ROLE_TECNICO, (int) $admin->fresh()->rol);
    }

    public function test_editar_un_admin_existente_no_cuenta_contra_el_limite(): void
    {
        $dep = $this->empresa(5);
        $admin = $this->usuario($dep, Usuario::ROLE_ADMIN_COM);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/usuarios/{$admin->id}", ['nombre' => 'Renombrado', 'rol' => Usuario::ROLE_ADMIN_COM])
            ->assertOk();
    }

    public function test_activar_un_plan_asigna_su_limite_de_admins(): void
    {
        $dep = $this->empresa(2);
        $servicio = app(LicenciaService::class);

        $servicio->activarLicencia($dep, $servicio->catalogoFallback()[6], 'mercadopago', 4050);

        $this->assertSame(30, (int) $dep->fresh()->limite_usuarios);
        $this->assertSame(1, (int) $dep->fresh()->limite_admins);
    }
}
