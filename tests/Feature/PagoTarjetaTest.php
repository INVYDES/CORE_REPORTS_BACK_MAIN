<?php

namespace Tests\Feature;

use App\Models\Dependencia;
use App\Models\PagoLicencia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PagoTarjetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.mercadopago.token' => 'TEST-access-token',
            'services.mercadopago.public_key' => 'TEST-public-key',
            'services.mercadopago.webhook_secret' => '',
        ]);
    }

    private function registrar(array $extra = []): array
    {
        return $this->postJson('/api/v1/public/register-compania', array_merge([
            'companyName' => 'Empresa Tarjeta', 'email' => 'tarjeta@empresa.com', 'password' => 'password123',
            'firstName' => 'Ana', 'lastNamePaternal' => 'Tarjeta', 'licenciaId' => 4, 'pasarela' => 'tarjeta',
        ], $extra))->assertCreated()->json();
    }

    private function codigoIntento(array $registro): string
    {
        parse_str((string) parse_url($registro['pago']['init_point'], PHP_URL_QUERY), $query);

        return $query['intento'];
    }

    private function fakePago(string $status = 'approved', string $detalle = 'accredited', float $monto = 1499): void
    {
        Http::fake([
            'api.mercadopago.com/v1/payments' => Http::response([
                'id' => 9988776655,
                'status' => $status,
                'status_detail' => $detalle,
                'transaction_amount' => $monto,
            ], 201),
        ]);
    }

    private function datosTarjeta(): array
    {
        return [
            'token' => 'card-token-123',
            'payment_method_id' => 'visa',
            'issuer_id' => '310',
            'installments' => 1,
            'payer' => ['email' => 'tarjeta@empresa.com'],
        ];
    }

    public function test_la_tarjeta_es_la_primera_forma_de_pago(): void
    {
        $this->getJson('/api/v1/licencias/pasarelas')
            ->assertOk()
            ->assertJsonPath('data.0.codigo', 'tarjeta')
            ->assertJsonPath('data.1.codigo', 'mercadopago');
    }

    public function test_registro_con_tarjeta_lleva_a_la_pantalla_de_pago(): void
    {
        $registro = $this->registrar();

        $this->assertSame('tarjeta', $registro['pago']['pasarela']);
        $this->assertStringContainsString('/licencias/pagar-tarjeta?intento=tj_', $registro['pago']['init_point']);

        $this->getJson('/api/v1/licencias/intento/'.$this->codigoIntento($registro))
            ->assertOk()
            ->assertJsonPath('data.monto', 1499)
            ->assertJsonPath('data.public_key', 'TEST-public-key')
            ->assertJsonPath('data.email', 'tarjeta@empresa.com')
            ->assertJsonPath('data.estado', 'pendiente');
    }

    public function test_pago_aprobado_activa_la_licencia_y_cobra_el_monto_del_plan(): void
    {
        $this->fakePago();
        $codigo = $this->codigoIntento($this->registrar());

        $this->postJson("/api/v1/licencias/intento/{$codigo}/pagar", $this->datosTarjeta() + ['transaction_amount' => 1])
            ->assertOk()
            ->assertJsonPath('data.estado', 'aprobado');

        // El monto lo fija el servidor, aunque el navegador mande otro.
        Http::assertSent(fn ($r) => $r->url() === 'https://api.mercadopago.com/v1/payments'
            && $r['transaction_amount'] == 1499
            && $r['token'] === 'card-token-123'
            && $r->hasHeader('X-Idempotency-Key'));

        $dep = Dependencia::where('nombre', 'Empresa Tarjeta')->first();
        $this->assertSame(10, (int) $dep->limite_usuarios);
        $this->assertSame(2, (int) $dep->limite_admins);

        $pago = PagoLicencia::first();
        $this->assertSame('aprobado', $pago->estado);
        $this->assertSame('tarjeta', $pago->metodo);
        $this->assertSame('9988776655', $pago->payment_id);

        $this->getJson("/api/v1/licencias/intento/{$codigo}")->assertJsonPath('data.estado', 'aprobado');
    }

    public function test_pago_rechazado_explica_el_motivo_y_permite_reintentar(): void
    {
        $this->fakePago('rejected', 'cc_rejected_insufficient_amount');
        $codigo = $this->codigoIntento($this->registrar());

        $this->postJson("/api/v1/licencias/intento/{$codigo}/pagar", $this->datosTarjeta())
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.estado', 'rechazado')
            ->assertJsonPath('data.mensaje', 'La tarjeta no tiene fondos suficientes.');

        $pago = PagoLicencia::first();
        $this->assertSame('pendiente', $pago->estado);
        $this->assertNull($pago->procesado_en);
    }

    public function test_intento_inexistente_responde_404(): void
    {
        $this->getJson('/api/v1/licencias/intento/tj_no-existe')->assertNotFound();
        $this->postJson('/api/v1/licencias/intento/otro/pagar', $this->datosTarjeta())->assertNotFound();
    }

    public function test_sin_public_key_no_se_ofrece_la_tarjeta(): void
    {
        config(['services.mercadopago.public_key' => '']);

        $codigos = collect($this->getJson('/api/v1/licencias/pasarelas')->json('data'))->pluck('codigo');

        $this->assertNotContains('tarjeta', $codigos);
        $this->assertContains('mercadopago', $codigos);
    }
}
