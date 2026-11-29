<?php

namespace App\Pagos;

use App\Models\Dependencia;
use App\Models\Licencia;
use App\Services\MercadoPagoCheckoutService;
use App\Services\MercadoPagoCuentaService;

class MercadoPagoPasarela implements PasarelaPago
{
    public function __construct(
        private MercadoPagoCheckoutService $checkout,
        private MercadoPagoCuentaService $cuenta,
    ) {}

    public function codigo(): string
    {
        return 'mercadopago';
    }

    public function nombre(): string
    {
        return 'Mercado Pago';
    }

    public function descripcion(): string
    {
        return 'Con tu cuenta o tarjetas guardadas en Mercado Pago';
    }

    public function disponible(): bool
    {
        return $this->cuenta->habilitado();
    }

    public function crearCobro(Dependencia $dependencia, Licencia $licencia, string $nombre, string $email): array
    {
        $pago = $this->checkout->crearPreferencia($dependencia, $licencia, $nombre, $email);

        return ['url' => $pago['init_point'], 'referencia' => $pago['preference_id']];
    }
}
