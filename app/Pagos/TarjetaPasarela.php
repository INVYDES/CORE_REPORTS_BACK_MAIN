<?php

namespace App\Pagos;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Services\MercadoPagoCheckoutService;
use App\Services\PagoTarjetaService;

/**
 * Tarjeta de crédito o débito capturada en una pantalla de CsRecords
 * (/licencias/pagar-tarjeta) con el formulario seguro de Mercado Pago.
 * El dinero entra a la misma cuenta de Mercado Pago configurada.
 */
class TarjetaPasarela implements PasarelaPago
{
    public function __construct(
        private PagoTarjetaService $tarjeta,
        private MercadoPagoCheckoutService $precios,
    ) {}

    public function codigo(): string
    {
        return 'tarjeta';
    }

    public function nombre(): string
    {
        return 'Tarjeta de crédito o débito';
    }

    public function descripcion(): string
    {
        return 'Escribe los datos de tu tarjeta aquí mismo';
    }

    public function disponible(): bool
    {
        return $this->tarjeta->disponible();
    }

    public function crearCobro(Dependencia $dependencia, Licencia $licencia, string $nombre, string $email): array
    {
        $codigo = $this->tarjeta->crearIntento($dependencia, $licencia, $this->precios->precio($licencia));
        $frontendUrl = rtrim((string) (config('services.frontend.url') ?: config('app.url')), '/');

        return [
            'url' => $frontendUrl.'/licencias/pagar-tarjeta?intento='.urlencode($codigo),
            'referencia' => $codigo,
        ];
    }
}
