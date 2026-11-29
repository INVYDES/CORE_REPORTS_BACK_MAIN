<?php

namespace App\Pagos;

use App\Models\Dependencia;
use App\Models\Licencia;

/**
 * Una pasarela de cobro de licencias (Mercado Pago, PayPal, …).
 *
 * Para agregar otra (Stripe, Conekta, OpenPay…): implementar esta interfaz,
 * registrarla en PasarelasPago::CLASES y agregar sus credenciales al panel.
 */
interface PasarelaPago
{
    /** Identificador estable que usan la API y el front: "mercadopago", "paypal"… */
    public function codigo(): string;

    public function nombre(): string;

    /** Texto corto para el cliente: medios de pago que acepta. */
    public function descripcion(): string;

    /** Está habilitada en Plataforma → Pagos y tiene credenciales. */
    public function disponible(): bool;

    /**
     * Inicia el cobro y devuelve la URL a la que se redirige al cliente.
     *
     * @return array{url: string, referencia: string}
     */
    public function crearCobro(Dependencia $dependencia, Licencia $licencia, string $nombre, string $email): array;
}
