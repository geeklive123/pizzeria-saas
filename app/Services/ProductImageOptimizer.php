<?php

namespace App\Services;

use App\Support\ProductImageVariants;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class ProductImageOptimizer
{
    public function supported(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromstring') && defined('IMG_WEBP') && (imagetypes() & IMG_WEBP) !== 0;
    }

    /** @return array{original:int,variants:array<int,array{bytes:int,existed:bool,skipped:bool}>} */
    public function optimize(string $path, bool $dryRun = false): array
    {
        if (! $this->supported()) {
            throw new RuntimeException('GD con soporte WebP no esta disponible.');
        }
        $disk = Storage::disk('product_images');
        if (! $disk->exists($path)) {
            throw new RuntimeException('Archivo original inexistente.');
        }
        $bytes = $disk->size($path);
        $modified = $disk->lastModified($path);
        $original = $disk->get($path);
        $dimensions = @getimagesizefromstring($original);
        if (! $dimensions || ! in_array($dimensions['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)
            || $dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] > 8000 || $dimensions[1] > 8000 || $dimensions[0] * $dimensions[1] > 16000000) {
            throw new RuntimeException('Imagen invalida o dimensiones fuera de limite.');
        }
        // Preserve animation by leaving animated originals untouched.
        if (($dimensions['mime'] === 'image/png' && str_contains($original, 'acTL'))
            || ($dimensions['mime'] === 'image/webp' && str_contains(substr($original, 12, 32), 'ANIM'))) {
            throw new RuntimeException('Imagen animada: se conserva el original.');
        }
        // GD does not reliably retain embedded color profiles; keep those originals.
        if (($dimensions['mime'] === 'image/jpeg' && (str_contains($original, "ICC_PROFILE\x00") || str_contains($original, 'Adobe')))
            || ($dimensions['mime'] === 'image/png' && str_contains($original, 'iCCP'))
            || ($dimensions['mime'] === 'image/webp' && str_contains(substr($original, 12), 'ICCP'))) {
            throw new RuntimeException('Imagen con perfil de color: se conserva el original.');
        }
        $orientation = $dimensions['mime'] === 'image/jpeg' ? $this->jpegOrientation($original) : 1;
        $source = @imagecreatefromstring($original);
        if (! $source) {
            throw new RuntimeException('Imagen corrupta o formato no soportado.');
        }
        $result = ['original' => $bytes, 'variants' => []];
        try {
            if (in_array($orientation, [2, 5, 7], true) && ! imageflip($source, IMG_FLIP_HORIZONTAL)) {
                throw new RuntimeException('No se pudo aplicar la orientacion.');
            }
            if ($orientation === 4 && ! imageflip($source, IMG_FLIP_VERTICAL)) {
                throw new RuntimeException('No se pudo aplicar la orientacion.');
            }
            $angle = match ($orientation) {
                3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0
            };
            if ($angle !== 0) {
                $rotated = imagerotate($source, $angle, 0);
                if (! $rotated) {
                    throw new RuntimeException('No se pudo aplicar la orientacion.');
                }
                imagedestroy($source);
                $source = $rotated;
            }
            $dimensions[0] = imagesx($source);
            $dimensions[1] = imagesy($source);
            foreach ([480, 800] as $maximum) {
                $target = ProductImageVariants::storefrontPath($path, $modified, $bytes, $maximum);
                if ($disk->exists($target)) {
                    $existing = @getimagesize($disk->path($target));
                    $expectedWidth = min($maximum, $dimensions[0]);
                    if ($existing && ($existing['mime'] ?? null) === 'image/webp' && $existing[0] === $expectedWidth && $existing[1] === max(1, (int) round($dimensions[1] * $expectedWidth / $dimensions[0]))) {
                        $result['variants'][$maximum] = ['bytes' => $disk->size($target), 'existed' => true, 'skipped' => false];

                        continue;
                    }
                }
                $width = min($maximum, $dimensions[0]);
                $height = max(1, (int) round($dimensions[1] * $width / $dimensions[0]));
                $image = imagecreatetruecolor($width, $height);
                if (! $image) {
                    throw new RuntimeException('No se pudo reservar memoria para la imagen.');
                }
                try {
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
                    imagefill($image, 0, 0, $transparent);
                    if (! imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $dimensions[0], $dimensions[1])) {
                        throw new RuntimeException('No se pudo redimensionar la imagen.');
                    }
                    ob_start();
                    try {
                        $encoded = imagewebp($image, null, 82);
                        $content = ob_get_contents();
                    } finally {
                        ob_end_clean();
                    }
                    if (! $encoded || ! is_string($content) || ! @getimagesizefromstring($content)) {
                        throw new RuntimeException('No se pudo codificar WebP.');
                    }
                    $skipped = strlen($content) >= $bytes;
                    if (! $dryRun && ! $skipped) {
                        $temporary = 'storefront-v1/tmp-'.Str::uuid().'.tmp';
                        try {
                            if (! $disk->put($temporary, $content) || ! $disk->move($temporary, $target)) {
                                throw new RuntimeException('No se pudo guardar la variante.');
                            }
                        } finally {
                            if ($disk->exists($temporary)) {
                                $disk->delete($temporary);
                            }
                        }
                    }
                    $result['variants'][$maximum] = ['bytes' => strlen($content), 'existed' => false, 'skipped' => $skipped];
                } finally {
                    imagedestroy($image);
                }
            }
        } finally {
            imagedestroy($source);
        }

        return $result;
    }

    /** Read the TIFF IFD0 orientation without requiring the optional PHP EXIF extension. */
    private function jpegOrientation(string $jpeg): int
    {
        $length = strlen($jpeg);
        $offset = 2;
        while ($offset + 4 <= $length && ord($jpeg[$offset]) === 0xFF) {
            while ($offset < $length && ord($jpeg[$offset]) === 0xFF) {
                $offset++;
            }
            if ($offset >= $length) {
                break;
            }
            $marker = ord($jpeg[$offset++]);
            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }
            if ($offset + 2 > $length) {
                throw new RuntimeException('Metadatos JPEG invalidos.');
            }
            $size = unpack('n', substr($jpeg, $offset, 2))[1];
            if ($size < 2 || $offset + $size > $length) {
                throw new RuntimeException('Metadatos JPEG invalidos.');
            }
            $segment = substr($jpeg, $offset + 2, $size - 2);
            $offset += $size;
            if ($marker !== 0xE1 || ! str_starts_with($segment, "Exif\x00\x00")) {
                continue;
            }
            $tiff = substr($segment, 6);
            $endian = substr($tiff, 0, 2);
            if (strlen($tiff) < 8 || ! in_array($endian, ['II', 'MM'], true)) {
                throw new RuntimeException('Metadatos EXIF invalidos.');
            }
            $short = $endian === 'II' ? 'v' : 'n';
            $long = $endian === 'II' ? 'V' : 'N';
            if (unpack($short, substr($tiff, 2, 2))[1] !== 42) {
                throw new RuntimeException('Metadatos EXIF invalidos.');
            }
            $ifd = unpack($long, substr($tiff, 4, 4))[1];
            if ($ifd + 2 > strlen($tiff)) {
                throw new RuntimeException('Metadatos EXIF invalidos.');
            }
            $count = unpack($short, substr($tiff, $ifd, 2))[1];
            if ($ifd + 2 + $count * 12 > strlen($tiff)) {
                throw new RuntimeException('Metadatos EXIF invalidos.');
            }
            for ($i = 0; $i < $count; $i++) {
                $entry = substr($tiff, $ifd + 2 + $i * 12, 12);
                if (unpack($short, substr($entry, 0, 2))[1] !== 0x0112) {
                    continue;
                }
                if (unpack($short, substr($entry, 2, 2))[1] !== 3 || unpack($long, substr($entry, 4, 4))[1] !== 1) {
                    throw new RuntimeException('Orientacion EXIF invalida.');
                }
                $orientation = unpack($short, substr($entry, 8, 2))[1];
                if ($orientation < 1 || $orientation > 8) {
                    throw new RuntimeException('Orientacion EXIF invalida.');
                }

                return $orientation;
            }

            return 1;
        }

        return 1;
    }
}
