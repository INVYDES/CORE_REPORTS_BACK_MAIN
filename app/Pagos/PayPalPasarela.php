<?php

namespace App\Pagos;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Services\MercadoPagoCheckoutService;
use App\Services\PayPalService;

class PayPalPasarela implements PasarelaPago
{
    public function __construct(
        private PayPalService $paypal,
        private MercadoPagoCheckoutService $precios,
    ) {}

    public function codigo(): string
    {
        return 'paypal';
    }

    public function nombre(): string
    {
        return 'PayPal';
    }

    public function descripcion(): string
    {
        return 'Saldo PayPal o tarjeta';
    }

    public function disponible(): bool
    {
        return $this->paypal->habilitado();
    }

    public function crearCobro(Dependencia $dependencia, Licencia $licencia, string $nombre, string $email): array
    {
        $orden = $this->paypal->crearOrden($dependencia, $licencia, $this->precios->precio($licencia));

        return ['url' => $orden['url'], 'referencia' => $orden['orden_id']];
    }
}
