<?php

namespace App\Services;

/**
 * Optimiza imágenes de evidencia fotográfica y localización a JPEG (.jpg) sRGB
 * sin metadatos EXIF, con lado máximo de 1200 px y peso objetivo <= 100 KB.
 */
class ImageOptimizationService
{
    public const MAX_BYTES = 102400; // 100 KB

    /**
     * Convierte y optimiza una imagen binaria a JPEG sRGB <= 100 KB.
     *
     * @return array{bytes: string, mime: string, extension: string, optimized: bool}
     */
    public function optimizeToJpeg(string $rawBytes, int $maxBytes = self::MAX_BYTES): array
    {
        if ($rawBytes === '' || ! extension_loaded('gd')) {
            return [
                'bytes' => $rawBytes,
                'mime' => 'application/octet-stream',
                'extension' => 'bin',
                'optimized' => false,
            ];
        }

        $info = @getimagesizefromstring($rawBytes);
        if (is_array($info)) {
            $w0 = (int) ($info[0] ?? 0);
            $h0 = (int) ($info[1] ?? 0);
            $type = (int) ($info[2] ?? 0);
            $orientation = $type === IMAGETYPE_JPEG ? $this->readExifOrientation($rawBytes) : 1;

            // Evita doble compresión si ya es JPEG sRGB <= 1200 px, <= 100 KB y orientación normal.
            if ($type === IMAGETYPE_JPEG && $orientation === 1 && $w0 > 0 && $h0 > 0 && max($w0, $h0) <= 1200 && strlen($rawBytes) <= $maxBytes) {
                return [
                    'bytes' => $rawBytes,
                    'mime' => 'image/jpeg',
                    'extension' => 'jpg',
                    'optimized' => true,
                ];
            }
        }

        $src = @imagecreatefromstring($rawBytes);
        if ($src === false) {
            return [
                'bytes' => $rawBytes,
                'mime' => 'application/octet-stream',
                'extension' => 'bin',
                'optimized' => false,
            ];
        }

        if (isset($type) && $type === IMAGETYPE_JPEG) {
            $src = $this->applyExifOrientation($src, $this->readExifOrientation($rawBytes));
        }

        $w0 = max(1, imagesx($src));
        $h0 = max(1, imagesy($src));
        $longest = max($w0, $h0);

        $passes = [
            [1200, [80, 75, 70, 65]],
            [1000, [80, 75, 70, 65]],
            [850, [65, 60]],
        ];

        $bestBytes = null;
        foreach ($passes as [$maxSide, $qualities]) {
            $scale = min(1.0, $maxSide / $longest);
            $targetW = max(1, (int) round($w0 * $scale));
            $targetH = max(1, (int) round($h0 * $scale));

            $dst = imagecreatetruecolor($targetW, $targetH);
            if ($dst === false) {
                continue;
            }
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefill($dst, 0, 0, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $w0, $h0);
            imageinterlace($dst, false);

            foreach ($qualities as $q) {
                ob_start();
                imagejpeg($dst, null, $q);
                $out = ob_get_clean();
                if (is_string($out) && $out !== '') {
                    $bestBytes = $out;
                    if (strlen($out) <= $maxBytes) {
                        imagedestroy($dst);
                        imagedestroy($src);

                        return [
                            'bytes' => $out,
                            'mime' => 'image/jpeg',
                            'extension' => 'jpg',
                            'optimized' => true,
                        ];
                    }
                }
            }
            imagedestroy($dst);
        }

        imagedestroy($src);

        return [
            'bytes' => $bestBytes ?: $rawBytes,
            'mime' => 'image/jpeg',
            'extension' => 'jpg',
            'optimized' => $bestBytes !== null,
        ];
    }

    private function readExifOrientation(string $rawBytes): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        try {
            $fp = fopen('php://temp', 'r+b');
            if ($fp === false) {
                return 1;
            }
            fwrite($fp, $rawBytes);
            rewind($fp);
            $exif = @exif_read_data($fp);
            fclose($fp);

            return (int) ($exif['Orientation'] ?? 1);
        } catch (\Throwable) {
            return 1;
        }
    }

    private function applyExifOrientation(\GdImage $img, int $orientation): \GdImage
    {
        $rotated = match ($orientation) {
            3 => @imagerotate($img, 180, 0),
            6 => @imagerotate($img, -90, 0),
            8 => @imagerotate($img, 90, 0),
            default => $img,
        };
        if ($rotated instanceof \GdImage && $rotated !== $img) {
            imagedestroy($img);
            $img = $rotated;
        }
        if (in_array($orientation, [2, 5, 7], true)) {
            @imageflip($img, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            @imageflip($img, IMG_FLIP_VERTICAL);
        }

        return $img;
    }
}

