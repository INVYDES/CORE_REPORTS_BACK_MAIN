<?php

namespace App\Pagos;

/**
 * Catálogo de pasarelas de cobro. El orden define cuál se ofrece primero.
 */
class PasarelasPago
{
    /** @var list<class-string<PasarelaPago>> */
    public const CLASES = [
        TarjetaPasarela::class,
        MercadoPagoPasarela::class,
        PayPalPasarela::class,
    ];

    /** Códigos válidos (mismo orden que CLASES), para validar peticiones. */
    public const CODIGOS = ['tarjeta', 'mercadopago', 'paypal'];

    /** @return list<PasarelaPago> */
    public function todas(): array
    {
        return array_map(fn (string $clase) => app($clase), self::CLASES);
    }

    /** @return list<PasarelaPago> */
    public function disponibles(): array
    {
        return array_values(array_filter($this->todas(), fn (PasarelaPago $p) => $p->disponible()));
    }

    /** @return list<string> */
    public function codigos(): array
    {
        return array_map(fn (PasarelaPago $p) => $p->codigo(), $this->todas());
    }

    public function obtener(?string $codigo): ?PasarelaPago
    {
        foreach ($this->todas() as $pasarela) {
            if ($pasarela->codigo() === $codigo) {
                return $pasarela;
            }
        }

        return null;
    }

    /**
     * La pasarela pedida si está disponible; sin código, la primera disponible.
     */
    public function elegir(?string $codigo): ?PasarelaPago
    {
        if ($codigo) {
            $pasarela = $this->obtener($codigo);

            return $pasarela && $pasarela->disponible() ? $pasarela : null;
        }

        return $this->disponibles()[0] ?? null;
    }

    /** @return list<array{codigo: string, nombre: string, descripcion: string}> */
    public function listaPublica(): array
    {
        return array_map(fn (PasarelaPago $p) => [
            'codigo' => $p->codigo(),
            'nombre' => $p->nombre(),
            'descripcion' => $p->descripcion(),
        ], $this->disponibles());
    }
}
