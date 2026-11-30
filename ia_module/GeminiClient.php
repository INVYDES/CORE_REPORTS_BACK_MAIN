<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Cliente cURL nativo de PHP hacia Google AI Studio (Gemini API).
 * Usa responseMimeType = application/json + responseSchema estricto para
 * garantizar respuestas JSON estructuradas y tolerancia total a fallos (HTTP 429/red).
 */
final class GeminiClient
{
    private string $apiKey;
    private string $model;
    private int $timeoutSec;

    public function __construct(?string $apiKey = null, ?string $model = null, ?int $timeoutSec = null)
    {
        $cfg = ia_get_config();
        $this->apiKey = trim((string) ($apiKey ?? $cfg['gemini_api_key']));
        $this->model = trim((string) ($model ?? $cfg['gemini_model'])) ?: 'gemini-3.8-flash';
        $this->timeoutSec = $timeoutSec ?? (int) $cfg['gemini_timeout_sec'];
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Clasifica un ticket o servicio programado recién creado:
     * normaliza categoria_ia, especialidad_requerida, sintoma_clave y resumen breve.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $especialidadesEmpresa
     * @return array{ok: bool, data?: array<string, mixed>, retryable?: bool, http_code?: int, error?: string}
     */
    public function clasificarIncidencia(array $payload, array $especialidadesEmpresa = []): array
    {
        $catalogoStr = $especialidadesEmpresa !== []
            ? implode(', ', $especialidadesEmpresa)
            : 'Eléctrico, Mecánico, Refrigeración, Climatización, Programado PLC, Electrónico, Control, Instrumentista, Electromecánico, Albañil, Redes, Sistemas computacionales, Desarrollo de software, Fontanero, Pailero, Soldador, Tubero, Segurista, Seguridad Patrimonial, Afanador, Pintor, Tablarroquero, Jardinero';

        $prompt = "Eres un clasificador experto en mantenimiento industrial y servicios técnicos de cReport.\n"
            . "Analiza la siguiente solicitud y devuelve UNICAMENTE el JSON solicitado.\n"
            . "Especialidades disponibles en esta empresa: {$catalogoStr}.\n"
            . "Reglas:\n"
            . "- Elige 'especialidad_requerida' priorizando exactamente una del catálogo disponible si aplica.\n"
            . "- 'categoria_ia' debe ser una categoría técnica limpia y normalizada (ej. Eléctrico, Climatización, Redes, Mecánico, Fontanero, etc.).\n"
            . "- 'sintoma_clave' debe resumir el problema técnico central en 3 a 8 palabras.\n"
            . "- 'resumen_recomendacion' debe dar en 1 frase breve qué revisar al atender la incidencia.\n\n"
            . 'Datos del registro: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'categoria_ia' => ['type' => 'STRING'],
                'especialidad_requerida' => ['type' => 'STRING'],
                'sintoma_clave' => ['type' => 'STRING'],
                'resumen_recomendacion' => ['type' => 'STRING'],
            ],
            'required' => [
                'categoria_ia',
                'especialidad_requerida',
                'sintoma_clave',
                'resumen_recomendacion',
            ],
        ];

        return $this->generateJson($prompt, $schema);
    }

    /**
     * Audita el cierre de un ticket o servicio programado comparándolo con los
     * últimos 3-5 cierres del mismo equipo/área dentro de la ventana de reincidencia.
     *
     * @param  array<string, mixed>  $cierreActual
     * @param  array<int, array<string, mixed>>  $cierresRecientes
     * @param  array<int, string>  $especialidadesEmpresa
     * @return array{ok: bool, data?: array<string, mixed>, retryable?: bool, http_code?: int, error?: string}
     */
    public function auditarCierre(
        array $cierreActual,
        array $cierresRecientes,
        int $diasVentana = 25,
        array $especialidadesEmpresa = []
    ): array {
        $catalogoStr = $especialidadesEmpresa !== []
            ? implode(', ', $especialidadesEmpresa)
            : 'Eléctrico, Mecánico, Refrigeración, Climatización, Programado PLC, Electrónico, Control, Instrumentista, Electromecánico, Albañil, Redes, Sistemas computacionales, Desarrollo de software, Fontanero, Pailero, Soldador, Tubero, Segurista, Seguridad Patrimonial, Afanador, Pintor, Tablarroquero, Jardinero';

        $prompt = "Eres un auditor técnico de calidad de mantenimiento en cReport.\n"
            . "Evalúa el cierre actual y compáralo con los cierres recientes del mismo equipo o área (ventana de {$diasVentana} días).\n"
            . "Especialidades disponibles: {$catalogoStr}.\n"
            . "Criterios:\n"
            . "1. Detecta si la solución fue un PARCHE TEMPORAL (es_parche = true) o un cierre definitivo (es_parche = false).\n"
            . "   - Si fue parche, indica en 'motivo_parche_texto' si se debió a falta de refacción/material/autorización o a una reparación provisional improvisada.\n"
            . "   - 'tipo_parche' debe ser 'definitivo', 'falta_material_autorizacion' o 'reparacion_provisional'.\n"
            . "2. Detecta si es REINCIDENCIA de alguno de los cierres recientes listados (misma falla/equipo/síntoma). Si aplica, coloca el ID numérico exacto en 'ticket_reincidencia_id'; si no es reincidencia, coloca 0.\n"
            . "3. Normaliza 'categoria_ia', 'especialidad_requerida' y 'sintoma_clave'.\n"
            . "4. Redacta 'resumen_auditoria' en máximo 2 frases ejecutivas.\n\n"
            . 'Cierre actual: ' . json_encode($cierreActual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            . 'Cierres recientes del mismo equipo/área: ' . json_encode($cierresRecientes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'categoria_ia' => ['type' => 'STRING'],
                'especialidad_requerida' => ['type' => 'STRING'],
                'sintoma_clave' => ['type' => 'STRING'],
                'es_parche' => ['type' => 'BOOLEAN'],
                'tipo_parche' => [
                    'type' => 'STRING',
                    'enum' => ['definitivo', 'falta_material_autorizacion', 'reparacion_provisional'],
                ],
                'motivo_parche_texto' => ['type' => 'STRING'],
                'ticket_reincidencia_id' => ['type' => 'INTEGER'],
                'resumen_auditoria' => ['type' => 'STRING'],
            ],
            'required' => [
                'categoria_ia',
                'especialidad_requerida',
                'sintoma_clave',
                'es_parche',
                'tipo_parche',
                'motivo_parche_texto',
                'ticket_reincidencia_id',
                'resumen_auditoria',
            ],
        ];

        return $this->generateJson($prompt, $schema);
    }

    /**
     * Ejecuta petición HTTP POST con cURL nativo hacia Gemini generateContent.
     *
     * @param  array<string, mixed>  $responseSchema
     * @return array{ok: bool, data?: array<string, mixed>, retryable?: bool, http_code?: int, error?: string}
     */
    private function generateJson(string $prompt, array $responseSchema): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'retryable' => false,
                'http_code' => 0,
                'error' => 'GEMINI_API_KEY no configurada en el servidor.',
            ];
        }

        if (! function_exists('curl_init')) {
            return [
                'ok' => false,
                'retryable' => false,
                'http_code' => 0,
                'error' => 'Extensión cURL de PHP no disponible.',
            ];
        }

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
            rawurlencode($this->model)
        );

        $body = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $prompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.15,
                'responseMimeType' => 'application/json',
                'responseSchema' => $responseSchema,
            ],
        ];

        $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            return [
                'ok' => false,
                'retryable' => false,
                'http_code' => 0,
                'error' => 'No se pudo serializar la solicitud para Gemini.',
            ];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'ok' => false,
                'retryable' => true,
                'http_code' => 0,
                'error' => 'No se pudo inicializar cURL.',
            ];
        }

        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_TIMEOUT => $this->timeoutSec,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSec),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        ];
        if (defined('CURLOPT_SSL_EC_CURVES')) {
            // Evita fragmentación MTU en OpenSSL 3.5+ (ML-KEM ClientHello > 1500B en redes NAT compartidas) manteniendo TLS 1.3
            $curlOpts[CURLOPT_SSL_EC_CURVES] = 'X25519:P-256:P-384';
        }
        curl_setopt_array($ch, $curlOpts);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $curlErr !== '') {
            return [
                'ok' => false,
                'retryable' => true,
                'http_code' => $httpCode,
                'error' => 'Error de red cURL: ' . ($curlErr ?: 'sin respuesta'),
            ];
        }

        if ($httpCode === 429 || $httpCode >= 500) {
            return [
                'ok' => false,
                'retryable' => true,
                'http_code' => $httpCode,
                'error' => "Gemini HTTP {$httpCode}: " . mb_substr((string) $raw, 0, 400),
            ];
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'ok' => false,
                'retryable' => false,
                'http_code' => $httpCode,
                'error' => "Gemini HTTP {$httpCode}: " . mb_substr((string) $raw, 0, 400),
            ];
        }

        $decoded = json_decode((string) $raw, true);
        if (! is_array($decoded)) {
            return [
                'ok' => false,
                'retryable' => true,
                'http_code' => $httpCode,
                'error' => 'Respuesta JSON inválida desde Gemini.',
            ];
        }

        $text = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            return [
                'ok' => false,
                'retryable' => true,
                'http_code' => $httpCode,
                'error' => 'Gemini devolvió contenido vacío.',
            ];
        }

        $parsed = json_decode($text, true);
        if (! is_array($parsed)) {
            return [
                'ok' => false,
                'retryable' => true,
                'http_code' => $httpCode,
                'error' => 'El texto de Gemini no pudo parsearse como JSON.',
            ];
        }

        return [
            'ok' => true,
            'http_code' => $httpCode,
            'data' => $parsed,
        ];
    }
}

