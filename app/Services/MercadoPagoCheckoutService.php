<?php

namespace App\Services;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Models\PagoLicencia;
use MercadoPago\Client\Preference\PreferenceClient;
use MercadoPago\MercadoPagoConfig;

/**
 * Crea el checkout de Mercado Pago (Checkout Pro) para cobrar una licencia.
 *
 * El cobro es solo con tarjeta de crédito o débito: se excluyen efectivo
 * (OXXO/tiendas), cajeros y transferencias. Si el cliente tiene sesión en
 * Mercado Pago ve sus tarjetas guardadas; si no, captura una nueva.
 */
class MercadoPagoCheckoutService
{
    /** Tipos de pago de Mercado Pago que no son tarjeta. */
    private const TIPOS_EXCLUIDOS = ['ticket', 'atm', 'bank_transfer'];

    public function precio(Licencia $licencia): float
    {
        return ($licencia->tipo === 'anual' && $licencia->precio_anual)
            ? (float) $licencia->precio_anual
            : (float) $licencia->precio;
    }

    /**
     * Crea la preferencia y registra el pago pendiente.
     *
     * @return array{init_point: string, preference_id: string}
     */
    public function crearPreferencia(Dependencia $dependencia, Licencia $licencia, string $nombre, string $email): array
    {
        $token = (string) config('services.mercadopago.token');
        if ($token === '') {
            throw new \RuntimeException('Mercado Pago no está configurado (MERCADOPAGO_ACCESS_TOKEN).');
        }
        MercadoPagoConfig::setAccessToken($token);

        $peticion = $this->peticion($dependencia, $licencia, $nombre, $email);
        $preference = (new PreferenceClient)->create($peticion);

        PagoLicencia::create([
            'dependencia_id' => $dependencia->id,
            'licencia_id' => $licencia->exists ? $licencia->id : null,
            'preferencia_id' => $preference->id,
            'external_reference' => $peticion['external_reference'],
            'estado' => 'pendiente',
            'metodo' => 'mercadopago',
            'monto' => $this->precio($licencia),
            'moneda' => 'MXN',
        ]);

        return [
            'init_point' => (string) $preference->init_point,
            'preference_id' => (string) $preference->id,
        ];
    }

    /**
     * Cuerpo de la preferencia de Checkout Pro.
     *
     * @return array<string, mixed>
     */
    public function peticion(Dependencia $dependencia, Licencia $licencia, string $nombre, string $email): array
    {
        $precio = $this->precio($licencia);
        $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.url')), '/');
        $referencia = 'CS-'.$licencia->id.'-'.$dependencia->id;

        return [
            'items' => [[
                'id' => (string) $licencia->id,
                'title' => $licencia->nombre.' — Licencia '.ucfirst((string) $licencia->tipo),
                'description' => 'Licencia CsRecords - '.$licencia->nombre,
                'quantity' => 1,
                'unit_price' => $precio,
                'currency_id' => 'MXN',
            ]],
            'payer' => [
                'name' => $nombre,
                'email' => $email,
            ],
            'payment_methods' => [
                'excluded_payment_types' => array_map(fn (string $id) => ['id' => $id], self::TIPOS_EXCLUIDOS),
            ],
            // Aprobado o rechazado al momento: con tarjeta no hay pagos "pendientes".
            'binary_mode' => true,
            'back_urls' => [
                'success' => $frontendUrl.'/licencias/exito',
                'failure' => $frontendUrl.'/licencias/error',
                'pending' => $frontendUrl.'/licencias/pendiente',
            ],
            'auto_return' => 'approved',
            'external_reference' => $referencia,
            'notification_url' => rtrim((string) config('app.url'), '/').'/api/v1/mercadopago/licencia-webhook',
            'statement_descriptor' => 'CsRecords',
            'metadata' => [
                'dependencia_id' => $dependencia->id,
                'licencia_id' => (int) $licencia->id,
                'tipo' => $licencia->tipo,
            ],
        ];
    }
}
