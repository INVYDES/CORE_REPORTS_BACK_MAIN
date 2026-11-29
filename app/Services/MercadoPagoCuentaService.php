<?php

namespace App\Services;

use App\Models\ConfiguracionPago;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MercadoPago\MercadoPagoConfig;

/**
 * Cuenta de Mercado Pago que recibe los cobros de licencias.
 *
 * El dinero entra a la cuenta dueña del Access Token del ambiente activo. La
 * configuración vive en la tabla configuracion_pagos (panel de plataforma);
 * si no hay nada guardado se usa el .env (MERCADOPAGO_ACCESS_TOKEN y
 * MERCADOPAGO_WEBHOOK_SECRET) para no romper instalaciones existentes.
 */
class MercadoPagoCuentaService
{
    private const API = 'https://api.mercadopago.com';

    private ?ConfiguracionPago $memo = null;

    private bool $cargado = false;

    public function configuracion(): ?ConfiguracionPago
    {
        if (! $this->cargado) {
            $this->cargado = true;
            $this->memo = Schema::hasTable('configuracion_pagos') ? ConfiguracionPago::query()->first() : null;
        }

        return $this->memo;
    }

    /** Fila de configuración, creándola si aún no existe. */
    public function obtenerOCrear(): ConfiguracionPago
    {
        $config = $this->configuracion() ?? ConfiguracionPago::create(['ambiente' => 'produccion', 'pagos_habilitados' => true]);
        $this->memo = $config;
        $this->cargado = true;

        return $config;
    }

    public function olvidar(): void
    {
        $this->memo = null;
        $this->cargado = false;
    }

    public function ambiente(): string
    {
        $ambiente = $this->configuracion()?->ambiente;

        return in_array($ambiente, ConfiguracionPago::AMBIENTES, true) ? $ambiente : 'produccion';
    }

    public function token(): string
    {
        $config = $this->configuracion();
        $propio = $config ? (string) $config->{'access_token_'.$this->ambiente()} : '';

        return $propio !== '' ? $propio : (string) config('services.mercadopago.token');
    }

    public function webhookSecret(): string
    {
        $config = $this->configuracion();
        $propio = $config ? (string) $config->{'webhook_secret_'.$this->ambiente()} : '';

        return $propio !== '' ? $propio : (string) config('services.mercadopago.webhook_secret');
    }

    /** Public Key del ambiente activo (formulario de tarjeta en el navegador). */
    public function publicKey(): string
    {
        $config = $this->configuracion();
        $propia = $config ? (string) $config->{'public_key_'.$this->ambiente()} : '';

        return $propia !== '' ? $propia : (string) config('services.mercadopago.public_key');
    }

    /** Mercado Pago reconoce la Public Key (consulta pública de medios de pago). */
    public function publicKeyValida(string $publicKey): bool
    {
        try {
            return Http::acceptJson()->timeout(15)
                ->get(self::API.'/v1/payment_methods', ['public_key' => $publicKey])
                ->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /** ID de usuario (collector) de la cuenta que debe recibir los pagos. */
    public function collectorId(): ?string
    {
        $config = $this->configuracion();
        $id = $config ? (string) $config->{'collector_id_'.$this->ambiente()} : '';

        return $id !== '' ? $id : null;
    }

    /** Se puede cobrar: pagos habilitados y hay un token para el ambiente activo. */
    public function habilitado(): bool
    {
        $config = $this->configuracion();

        if ($config && ! $config->pagos_habilitados) {
            return false;
        }

        return $this->token() !== '';
    }

    /** Configura el SDK con el token del ambiente activo. */
    public function aplicar(): void
    {
        $token = $this->token();

        if ($token === '') {
            throw new \RuntimeException('Mercado Pago no está configurado. Agrega el Access Token en Plataforma → Pagos.');
        }

        MercadoPagoConfig::setAccessToken($token);
    }

    /** El pago se cobró en la cuenta configurada (si hay un collector definido). */
    public function esCuentaPropia(?int $collectorDelPago): bool
    {
        $esperado = $this->collectorId();

        return $esperado === null || ($collectorDelPago !== null && (string) $collectorDelPago === $esperado);
    }

    /**
     * Consulta a Mercado Pago de quién es un Access Token: así el panel muestra
     * a qué cuenta entrará el dinero antes de activarla.
     *
     * @return array{id: string, nickname: ?string, email: ?string, nombre: string, pais: ?string, sitio: ?string}
     */
    public function consultarCuenta(string $token): array
    {
        $respuesta = Http::withToken($token)
            ->acceptJson()
            ->timeout(15)
            ->get(self::API.'/users/me');

        if ($respuesta->status() === 401 || $respuesta->status() === 403) {
            throw new \RuntimeException('Mercado Pago rechazó el Access Token. Revisa que esté completo y vigente.');
        }

        if (! $respuesta->successful() || ! $respuesta->json('id')) {
            throw new \RuntimeException('No se pudo consultar la cuenta en Mercado Pago (HTTP '.$respuesta->status().').');
        }

        $datos = $respuesta->json();

        return [
            'id' => (string) $datos['id'],
            'nickname' => $datos['nickname'] ?? null,
            'email' => $datos['email'] ?? null,
            'nombre' => trim(($datos['first_name'] ?? '').' '.($datos['last_name'] ?? '')),
            'pais' => $datos['country_id'] ?? null,
            'sitio' => $datos['site_id'] ?? null,
        ];
    }
}
