<?php

namespace App\Services;

use App\Models\Reporte;
use Symfony\Component\HttpFoundation\Response;

class ReportePdfService
{
    private array $pages = [];
    private int $currentPage = -1;
    private float $pageWidth = 612.0;
    private float $pageHeight = 792.0;
    private float $marginLeft = 28.35; // 10 mm = 1 cm exacto
    private float $contentWidth = 555.3; // 612 - 2 * 28.35 (195.9 mm)
    private float $bodyTopY = 690.0; // Debajo de margen superior 1 cm + cabecera repetible
    private float $bodyMinY = 38.0; // Margen inferior >= 1 cm (28.35 pt)
    private ?string $cachedPdf = null;

    public function __construct(private Reporte $reporte) {}

    public function output(): string
    {
        if ($this->cachedPdf !== null) {
            return $this->cachedPdf;
        }

        $this->build();
        $this->cachedPdf = $this->compile();

        return $this->cachedPdf;
    }

    public function download(string $filename = 'document.pdf'): Response
    {
        $content = $this->output();

        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Content-Length' => strlen($content),
        ]);
    }

    private function newPage(): void
    {
        $this->currentPage++;
        $this->pages[$this->currentPage] = '';
    }

    private function append(string $cmd): void
    {
        if ($this->currentPage < 0) {
            $this->newPage();
        }
        $this->pages[$this->currentPage] .= $cmd."\n";
    }

    private function escape(string $text): string
    {
        // Convertir a Windows-1252 para fuentes Type 1 (Helvetica) con soporte de acentos en español
        $win = @mb_convert_encoding($text, 'Windows-1252', 'UTF-8');
        if ($win === false || $win === '') {
            $win = utf8_decode($text);
        }

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $win);
    }

    private function rect(float $x, float $y, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $lw = 1.0): void
    {
        $cmd = 'q ';
        $hasFill = is_array($fill) && count($fill) >= 3;
        $hasStroke = is_array($stroke) && count($stroke) >= 3;

        if ($hasStroke) {
            $cmd .= sprintf('%.3F %.3F %.3F RG %.2F w ', $stroke[0], $stroke[1], $stroke[2], $lw);
        }
        if ($hasFill) {
            $cmd .= sprintf('%.3F %.3F %.3F rg ', $fill[0], $fill[1], $fill[2]);
        }
        $cmd .= sprintf('%.2F %.2F %.2F %.2F re ', $x, $y, $w, $h);

        if ($hasFill && $hasStroke) {
            $cmd .= 'B Q';
        } elseif ($hasFill) {
            $cmd .= 'f Q';
        } elseif ($hasStroke) {
            $cmd .= 'S Q';
        } else {
            $cmd .= 'n Q';
        }

        $this->append($cmd);
    }

    private function line(float $x1, float $y1, float $x2, float $y2, array $stroke = [0, 0, 0], float $lw = 1.0): void
    {
        $cmd = sprintf('q %.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S Q',
            $stroke[0], $stroke[1], $stroke[2], $lw, $x1, $y1, $x2, $y2);
        $this->append($cmd);
    }

    private function text(float $x, float $y, string $str, string $font = 'F1', float $size = 9.0, array $rgb = [0, 0, 0]): void
    {
        $escaped = $this->escape($str);
        $cmd = sprintf('BT /%s %.2F Tf %.3F %.3F %.3F rg 1 0 0 1 %.2F %.2F Tm (%s) Tj ET',
            $font, $size, $rgb[0], $rgb[1], $rgb[2], $x, $y, $escaped);
        $this->append($cmd);
    }

    private function wrapText(string $text, int $maxChars = 100): array
    {
        $lines = [];
        $paragraphs = preg_split('/\r?\n+/', trim($text));
        $first = true;
        foreach ($paragraphs as $p) {
            $p = trim($p);
            if ($p === '') continue;
            if (!$first) {
                $lines[] = '';
            }
            $first = false;
            $words = preg_split('/\s+/', $p);
            $cur = '';
            foreach ($words as $w) {
                if ($w === '') continue;
                if ($cur === '') {
                    $cur = $w;
                } elseif (mb_strlen($cur . ' ' . $w) <= $maxChars) {
                    $cur .= ' ' . $w;
                } else {
                    $lines[] = $cur;
                    $cur = $w;
                }
            }
            if ($cur !== '') {
                $lines[] = $cur;
            }
        }
        return $lines;
    }

    private function drawSectionBox(string $title, string $content, float &$y, float $minY = 38.0): void
    {
        $raw = trim($content);
        if ($raw === '') {
            $raw = 'Sin información.';
        }

        $paragraphs = preg_split('/\r?\n+/', $raw);
        $paragraphs = array_filter(array_map('trim', $paragraphs));
        if (empty($paragraphs)) {
            $paragraphs = ['Sin información.'];
        }

        $allLines = [];
        $charsPerLine = 102;
        foreach ($paragraphs as $p) {
            $pLines = $this->wrapText($p, $charsPerLine);
            foreach ($pLines as $l) {
                $allLines[] = $l;
            }
            $allLines[] = ''; // Espacio entre párrafos
        }
        if (!empty($allLines) && end($allLines) === '') {
            array_pop($allLines);
        }

        $lineHeight = 12.5;
        $totalHeight = 18.0 + (count($allLines) * $lineHeight) + 8.0;

        // Si no cabe ni el título + primera línea en la página actual, saltar a nueva página debajo de cabecera
        if ($y - min($totalHeight, 36.0) < $minY) {
            $this->newPage();
            $y = $this->bodyTopY;
        }

        $x = $this->marginLeft;

        // Título de la sección en negrita negro mayúsculas (igual que en Vista Previa)
        $this->text($x, $y - 12.0, mb_strtoupper($title), 'F2', 9.5, [0.06, 0.09, 0.16]);
        $y -= 16.0;

        // Párrafos limpios con texto oscuro sin recuadros azules
        $textY = $y - 10.0;
        foreach ($allLines as $line) {
            if ($textY < $minY) {
                $this->newPage();
                $y = $this->bodyTopY;
                $textY = $y - 10.0;
            }
            if ($line !== '') {
                $this->text($x, $textY, $line, 'F1', 8.5, [0.06, 0.09, 0.16]);
            }
            $textY -= $lineHeight;
        }

        $y = $textY - 6.0;
    }

    private function build(): void
    {
        $this->reporte->loadMissing([
            'creador', 'responsable', 'ticket', 'servicio', 'area', 'equipo',
            'ejecutores.usuario', 'materiales.material', 'evidencias', 'dependencia'
        ]);

        $rawDesarrollo = (string) ($this->reporte->desarrollo ?? '');
        $meta = [];
        if (preg_match('/<!--CORE_META:([\s\S]*?)-->\s*$/', $rawDesarrollo, $m)) {
            $decoded = json_decode($m[1], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }
        $cleanDesarrollo = trim((string) preg_replace('/\n*<!--CORE_META:([\s\S]*?)-->\s*$/', '', $rawDesarrollo));

        $empresa = $this->reporte->dependencia;
        $empresaNombre = $empresa?->nombre ?: 'CoreReports';
        $folio = (string) preg_replace('/^(TKT|REP|SRV)-20(\d{2}\d*-)/i', '$1-$2', (string) ($this->reporte->folio ?: 'REP-000'));
        $creador = $this->reporte->creador ? trim($this->reporte->creador->nombre.' '.$this->reporte->creador->apellidos) : '—';
        $puesto = $meta['cargo'] ?? ($this->reporte->creador?->puesto ?? 'Especialista Técnico');
        $numEmpleado = $this->reporte->creador?->numero_empleado ?? str_pad((string) ($this->reporte->creador?->id ?? '001'), 3, '0', STR_PAD_LEFT);
        $correo = $this->reporte->creador?->email ?? $empresa?->email ?? '—';
        $fecha = $this->reporte->fecha_inicio ? $this->reporte->fecha_inicio->format('Y-m-d') : ($this->reporte->created_at ? $this->reporte->created_at->format('Y-m-d') : '—');
        $origenFolioRaw = preg_replace('/^(Ticket|Servicio):\s*/i', '', (string) ($this->reporte->ticket?->folio ?? $this->reporte->servicio?->folio ?? '0000'));
        $origenFolio = (string) preg_replace('/^(TKT|REP|SRV)-20(\d{2}\d*-)/i', '$1-$2', (string) $origenFolioRaw);
        $areaNombre = $meta['areaTexto'] ?? ($this->reporte->area?->nombre ?? 'Área General');
        $responsableArea = $meta['responsable'] ?? ($this->reporte->responsable ? trim($this->reporte->responsable->nombre.' '.$this->reporte->responsable->apellidos) : '—');

        $catMap = [
            'preventivo' => 'MANTENIMIENTO PREVENTIVO',
            'correctivo' => 'MANTENIMIENTO CORRECTIVO',
            'instalacion' => 'INSTALACIÓN',
            'mejora' => 'MEJORA',
            'diagnostico' => 'DIAGNÓSTICO',
            'construccion' => 'CONSTRUCCIÓN',
            'puesta_en_marcha' => 'PUESTA EN MARCHA',
        ];
        $rawCat = trim((string) ($this->reporte->categoria ?? ''));
        $categoriaUpper = $rawCat !== ''
            ? ($catMap[mb_strtolower($rawCat)] ?? mb_strtoupper($rawCat))
            : '';
        $subtituloReporte = $categoriaUpper !== ''
            ? "REPORTE DE SERVICIO / {$categoriaUpper}"
            : 'REPORTE DE SERVICIO';
        $falla = $meta['falla'] ?? $meta['fallaLibre'] ?? ($this->reporte->ticket?->asunto ?? 'Sin falla reportada.');
        $conclusion = $meta['conclusion'] ?? ($this->reporte->estatus === 'finalizado' ? 'Trabajo finalizado satisfactoriamente.' : 'Trabajo en proceso, pendiente de finalización.');

        $inicio = $this->reporte->fecha_inicio ? $this->reporte->fecha_inicio->format('H:i') : '--:--';
        $fin = $this->reporte->fecha_fin ? $this->reporte->fecha_fin->format('H:i') : '--:--';
        $totalHoras = '0h 0m';
        if ($this->reporte->fecha_inicio && $this->reporte->fecha_fin) {
            $diffMins = $this->reporte->fecha_inicio->diffInMinutes($this->reporte->fecha_fin);
            $h = floor($diffMins / 60);
            $m = $diffMins % 60;
            $totalHoras = "{$h}h {$m}m";
        }
        $esEnTercero = isset($meta['esEnTercero'])
            ? (bool) $meta['esEnTercero']
            : (bool) ($this->reporte->hora_salida || $this->reporte->hora_llegada || $this->reporte->hora_regreso);
        $salidaBase = $this->reporte->hora_salida ? $this->reporte->hora_salida->format('H:i') : '--:--';
        $llegadaSitio = $this->reporte->hora_llegada ? $this->reporte->hora_llegada->format('H:i') : '--:--';
        $regresoBase = $this->reporte->hora_regreso ? $this->reporte->hora_regreso->format('H:i') : '--:--';
        $arrastreMins = 0;
        if ($this->reporte->hora_salida && $this->reporte->hora_llegada && $this->reporte->hora_llegada->gt($this->reporte->hora_salida)) {
            $arrastreMins += $this->reporte->hora_salida->diffInMinutes($this->reporte->hora_llegada);
        }
        if ($this->reporte->fecha_fin && $this->reporte->hora_regreso && $this->reporte->hora_regreso->gt($this->reporte->fecha_fin)) {
            $arrastreMins += $this->reporte->fecha_fin->diffInMinutes($this->reporte->hora_regreso);
        }
        $tiempoArrastre = sprintf('%dh %dm', (int) floor($arrastreMins / 60), $arrastreMins % 60);

        $this->newPage();
        $x = $this->marginLeft;
        $w = $this->contentWidth;
        $y = $this->bodyTopY;

        // ================= DATOS GENERALES =================
        $this->text($x, $y - 10.0, 'DATOS GENERALES', 'F2', 9.5, [0.06, 0.09, 0.16]);
        $y -= 16.0;

        $col1 = $x;
        $col2 = $x + 277.0;
        $lineY = $y - 8.0;
        $dy = 13.0;

        $this->text($col1, $lineY, 'Responsable: ' . $creador, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $this->text($col2, $lineY, 'OT/OC/Ticket: ' . $origenFolio, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $lineY -= $dy;

        $this->text($col1, $lineY, 'Puesto: ' . $puesto, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $this->text($col2, $lineY, 'Área: ' . $areaNombre, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $lineY -= $dy;

        $this->text($col1, $lineY, 'No. Empleado: ' . $numEmpleado, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $this->text($col2, $lineY, 'Responsable de Área: ' . $responsableArea, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $lineY -= $dy;

        $this->text($col1, $lineY, 'Fecha: ' . $fecha, 'F1', 8.5, [0.06, 0.09, 0.16]);
        $this->text($col2, $lineY, 'Correos: ' . $correo, 'F1', 8.5, [0.06, 0.09, 0.16]);

        $y = $lineY - 8.0;

        // Línea separadora horizontal negra (igual a Vista Previa)
        $this->line($x, $y, $x + $w, $y, [0, 0, 0], 1.5);
        $y -= 12.0;

        // ================= SECCIONES DE TEXTO =================
        $this->drawSectionBox('DESCRIPCIÓN DE LA FALLA REPORTADA', $falla, $y);
        $this->drawSectionBox('DESCRIPCIÓN DEL SERVICIO', $cleanDesarrollo ?: 'Sin descripción de actividades.', $y);
        $this->drawSectionBox('CONCLUSIÓN DEL SERVICIO', $conclusion, $y);

        // ================= TIEMPOS =================
        if ($y - 36.0 < $this->bodyMinY) {
            $this->newPage();
            $y = $this->bodyTopY;
        }

        if ($esEnTercero) {
            $strTiempos1 = "Tiempos:   Salida Base: {$salidaBase}   Llegada a Sitio: {$llegadaSitio}   Inicio: {$inicio}   Fin: {$fin}   Regreso a Base: {$regresoBase}";
            $strTiempos2 = "Trabajo Neto: {$totalHoras}     Tiempo de Arrastre: {$tiempoArrastre}";
            $this->text($x, $y - 12.0, $strTiempos1, 'F2', 8.5, [0.06, 0.09, 0.16]);
            $this->text($x, $y - 26.0, $strTiempos2, 'F2', 8.5, [0.06, 0.09, 0.16]);
            $y -= 36.0;
        } else {
            $strTiempos = "Tiempos:     Inicio: {$inicio}     Fin: {$fin}     Total: {$totalHoras}";
            $this->text($x, $y - 12.0, $strTiempos, 'F2', 9.0, [0.06, 0.09, 0.16]);
            $y -= 22.0;
        }

        // ================= MATERIALES (SI TIENE) =================
        if ($this->reporte->materiales->isNotEmpty()) {
            if ($y - 46.0 < $this->bodyMinY) {
                $this->newPage();
                $y = $this->bodyTopY;
            }

            // Título
            $this->text($x, $y - 12.0, 'MATERIALES UTILIZADOS', 'F2', 9.5, [0.06, 0.09, 0.16]);
            $y -= 16.0;

            // Encabezado de tabla en gris azulado con borde
            $this->rect($x, $y - 13.0, $w, 13.0, [0.93, 0.95, 0.97], [0.28, 0.33, 0.41], 1.0);
            $this->text($x + 6.0, $y - 9.5, 'Item', 'F2', 7.5, [0.06, 0.09, 0.16]);
            $this->text($x + 40.0, $y - 9.5, 'Descripción', 'F2', 7.5, [0.06, 0.09, 0.16]);
            $this->text($x + 390.0, $y - 9.5, 'Cantidad', 'F2', 7.5, [0.06, 0.09, 0.16]);
            $this->text($x + 470.0, $y - 9.5, 'Unidad', 'F2', 7.5, [0.06, 0.09, 0.16]);
            $y -= 13.0;

            // Filas con salto de página limpio si excede el margen inferior de 1 cm
            foreach ($this->reporte->materiales as $idx => $mat) {
                if ($y - 12.0 < $this->bodyMinY) {
                    $this->newPage();
                    $y = $this->bodyTopY;
                    $this->rect($x, $y - 13.0, $w, 13.0, [0.93, 0.95, 0.97], [0.28, 0.33, 0.41], 1.0);
                    $this->text($x + 6.0, $y - 9.5, 'Item', 'F2', 7.5, [0.06, 0.09, 0.16]);
                    $this->text($x + 40.0, $y - 9.5, 'Descripción', 'F2', 7.5, [0.06, 0.09, 0.16]);
                    $this->text($x + 390.0, $y - 9.5, 'Cantidad', 'F2', 7.5, [0.06, 0.09, 0.16]);
                    $this->text($x + 470.0, $y - 9.5, 'Unidad', 'F2', 7.5, [0.06, 0.09, 0.16]);
                    $y -= 13.0;
                }

                $itemNum = (string) ($idx + 1);
                $matNom = (string) ($mat->material?->nombre ?? 'Material');
                $matCant = (string) $mat->cantidad;
                $matUni = (string) ($mat->material?->unidad_medida ?? 'Pza');

                $fillRow = ($idx % 2 === 1) ? [0.98, 0.98, 0.99] : [1, 1, 1];
                $this->rect($x, $y - 12.0, $w, 12.0, $fillRow, [0.28, 0.33, 0.41], 0.6);

                $this->text($x + 6.0, $y - 9.0, $itemNum, 'F1', 7.5, [0.06, 0.09, 0.16]);
                $this->text($x + 40.0, $y - 9.0, mb_strimwidth($matNom, 0, 62, '...'), 'F1', 7.5, [0.06, 0.09, 0.16]);
                $this->text($x + 390.0, $y - 9.0, $matCant, 'F1', 7.5, [0.06, 0.09, 0.16]);
                $this->text($x + 470.0, $y - 9.0, $matUni, 'F1', 7.5, [0.06, 0.09, 0.16]);

                $y -= 12.0;
            }
            $y -= 12.0;
        }

        // ================= FIRMAS =================
        if ($y - 68.0 < $this->bodyMinY) {
            $this->newPage();
            $y = $this->bodyTopY;
        }

        // Anclar siempre las firmas al pie de la última página
        $sigY = $this->bodyMinY + 6.0;
        $sigW = 210.0;

        // Firma Revisó
        $this->text($x + 12.0, $sigY + 38.0, 'Revisó:', 'F2', 9.0, [0.06, 0.09, 0.16]);
        $this->line($x + 12.0, $sigY + 12.0, $x + 12.0 + $sigW, $sigY + 12.0, [0.06, 0.09, 0.16], 1.0);
        $this->text($x + 64.0, $sigY + 2.0, 'NOMBRE Y FIRMA', 'F2', 7.5, [0.06, 0.09, 0.16]);

        // Firma Elaboró
        $sigX2 = $x + $w - $sigW - 12.0;
        $this->text($sigX2, $sigY + 38.0, 'Elaboró:', 'F2', 9.0, [0.06, 0.09, 0.16]);
        $this->line($sigX2, $sigY + 12.0, $sigX2 + $sigW, $sigY + 12.0, [0.06, 0.09, 0.16], 1.0);
        $this->text($sigX2 + 52.0, $sigY + 2.0, 'NOMBRE Y FIRMA', 'F2', 7.5, [0.06, 0.09, 0.16]);

        // ================= CABECERA REPETIDA EN TODAS LAS PÁGINAS (MARGEN 1 CM = 28.35 PT) =================
        $totalPages = count($this->pages);
        $hdrTop = $this->pageHeight - 28.35; // 763.65 pt (1 cm desde borde superior)
        $hdrH = 60.0;
        $hdrBottom = $hdrTop - $hdrH; // 703.65 pt
        $row1H = 25.0;
        $rowSplitY = $hdrTop - $row1H; // 738.65 pt
        $col1W = round($w * 0.26, 2); // 144.38 pt
        $col2W = round($w * 0.55, 2); // 305.42 pt
        $col3W = $w - $col1W - $col2W; // 105.50 pt
        $col2X = $x + $col1W;
        $col3X = $col2X + $col2W;
        $borderRgb = [0.28, 0.33, 0.41]; // #475569

        for ($i = 0; $i < $totalPages; $i++) {
            $this->currentPage = $i;
            $pageLabel = sprintf('PÁGINA: %d de %d', $i + 1, $totalPages);

            // Marco base blanco
            $this->rect($x, $hdrBottom, $w, $hdrH, [1, 1, 1], $borderRgb, 1.4);
            // Fondo celda superior derecha (#edf3f8)
            $this->rect($col3X, $rowSplitY, $col3W, $row1H, [0.93, 0.95, 0.97], $borderRgb, 1.2);
            // Fondo celda inferior derecha (#1e293b)
            $this->rect($col3X, $hdrBottom, $col3W, $hdrH - $row1H, [0.12, 0.16, 0.23], $borderRgb, 1.2);

            // Líneas divisorias internas
            $this->line($col2X, $hdrBottom, $col2X, $hdrTop, $borderRgb, 1.2);
            $this->line($col2X, $rowSplitY, $x + $w, $rowSplitY, $borderRgb, 1.2);

            // Columna izquierda: iniciales empresa
            $initials = mb_strtoupper(mb_substr($empresaNombre, 0, 4));
            $this->text($x + 42.0, $hdrBottom + 23.0, $initials, 'F2', 16.0, [0.06, 0.09, 0.16]);

            // Columna central fila 1: Nombre de la empresa centrado aprox.
            $empUpper = mb_strimwidth(mb_strtoupper($empresaNombre), 0, 46, '...');
            $empOffset = max(8.0, ($col2W - (mb_strlen($empUpper) * 5.3)) / 2.0);
            $this->text($col2X + $empOffset, $rowSplitY + 8.5, $empUpper, 'F2', 9.5, [0.06, 0.09, 0.16]);

            // Columna central fila 2: REPORTE DE SERVICIO / {CATEGORÍA}
            $subUpper = mb_strimwidth($subtituloReporte, 0, 50, '...');
            $subOffset = max(8.0, ($col2W - (mb_strlen($subUpper) * 4.9)) / 2.0);
            $this->text($col2X + $subOffset, $hdrBottom + 13.5, $subUpper, 'F2', 8.8, [0.06, 0.09, 0.16]);

            // Columna derecha fila 1: PÁGINA: X de Y
            $pgOffset = max(8.0, ($col3W - (mb_strlen($pageLabel) * 4.6)) / 2.0);
            $this->text($col3X + $pgOffset, $rowSplitY + 9.0, $pageLabel, 'F2', 8.0, [0.06, 0.09, 0.16]);

            // Columna derecha fila 2: Folio en blanco
            $folOffset = max(6.0, ($col3W - (mb_strlen($folio) * 4.8)) / 2.0);
            $this->text($col3X + $folOffset, $hdrBottom + 13.5, $folio, 'F2', 8.5, [1, 1, 1]);
        }
    }

    private function compile(): string
    {
        $totalPages = count($this->pages);
        $offsets = [];
        $buf = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n";

        // Objeto 1: Catálogo
        $offsets[1] = strlen($buf);
        $buf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";

        // Objeto 4..6: Fuentes estándar Helvetica
        $offsets[4] = strlen($buf);
        $buf .= "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>\nendobj\n";

        $offsets[5] = strlen($buf);
        $buf .= "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>\nendobj\n";

        $offsets[6] = strlen($buf);
        $buf .= "6 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>\nendobj\n";

        // Páginas y streams:
        // Cada página 'i' (0-indexed) usará:
        // PageObj = 7 + (i * 2)
        // StreamObj = 8 + (i * 2)
        $kids = [];
        for ($i = 0; $i < $totalPages; $i++) {
            $pageObjId = 7 + ($i * 2);
            $kids[] = "{$pageObjId} 0 R";
        }

        // Objeto 2: Pages tree
        $offsets[2] = strlen($buf);
        $kidsStr = implode(' ', $kids);
        $buf .= "2 0 obj\n<< /Type /Pages /Kids [{$kidsStr}] /Count {$totalPages} >>\nendobj\n";

        // Objeto 3: Resources dict común
        $offsets[3] = strlen($buf);
        $buf .= "3 0 obj\n<< /Font << /F1 4 0 R /F2 5 0 R /F3 6 0 R >> /ProcSet [/PDF /Text] >>\nendobj\n";

        for ($i = 0; $i < $totalPages; $i++) {
            $pageObjId = 7 + ($i * 2);
            $streamObjId = 8 + ($i * 2);
            $streamContent = $this->pages[$i];
            $streamLen = strlen($streamContent);

            // Page Object
            $offsets[$pageObjId] = strlen($buf);
            $buf .= "{$pageObjId} 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources 3 0 R /Contents {$streamObjId} 0 R >>\nendobj\n";

            // Stream Object
            $offsets[$streamObjId] = strlen($buf);
            $buf .= "{$streamObjId} 0 obj\n<< /Length {$streamLen} >>\nstream\n{$streamContent}\nendstream\nendobj\n";
        }

        $totalObjs = 6 + ($totalPages * 2);
        $xrefOffset = strlen($buf);

        $buf .= "xref\n0 " . ($totalObjs + 1) . "\n";
        $buf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $totalObjs; $i++) {
            $buf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $buf .= "trailer\n<< /Size " . ($totalObjs + 1) . " /Root 1 0 R >>\n";
        $buf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $buf;
    }
}

