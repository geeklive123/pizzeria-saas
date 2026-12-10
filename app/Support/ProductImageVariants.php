<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Throwable;

/** Resolves pre-generated thumbnails; it never creates files during a request. */
class ProductImageVariants
{
    private array $resolved = [];

    public static function thumbnailPath(string $path, int $modified, int $bytes, int $width): string
    {
        return 'thumbnails/'.sha1($path.'|'.$modified.'|'.$bytes).'-'.$width.'.webp';
    }

    public static function storefrontPath(string $path, int $modified, int $bytes, int $width): string
    {
        return 'storefront-v1/'.sha1($path.'|'.$modified.'|'.$bytes.'|webp82').'-'.$width.'.webp';
    }

    /** @return array{srcset:?string} */
    public function storefront(?string $path): array
    {
        if (! $path) {
            return ['srcset' => null];
        }
        try {
            $disk = Storage::disk('product_images');
            if (! $disk->exists($path)) {
                return ['srcset' => null];
            }
            $modified = $disk->lastModified($path);
            $bytes = $disk->size($path);
            $sources = [];
            foreach ([480, 800] as $maximum) {
                $variant = self::storefrontPath($path, $modified, $bytes, $maximum);
                if (! $disk->exists($variant) || $disk->size($variant) >= $bytes) {
                    continue;
                }
                $size = @getimagesize($disk->path($variant));
                if (! $size || ($size['mime'] ?? null) !== 'image/webp' || $size[0] < 1) {
                    continue;
                }
                $sources[$size[0]] = $disk->url($variant).' '.$size[0].'w';
            }
            ksort($sources);

            return ['srcset' => $sources ? implode(', ', $sources) : null];
        } catch (Throwable) {
            return ['srcset' => null];
        }
    }

    /** @return array{card:string, modal:string, srcset:?string} */
    public function resolve(?string $path): array
    {
        $key = $path ?? '';

        return $this->resolved[$key] ??= $this->resolveOnce($path);
    }

    private function resolveOnce(?string $path): array
    {
        $fallback = asset('images/product-placeholder.svg');
        if (! $path) {
            return ['card' => $fallback, 'modal' => $fallback, 'srcset' => null];
        }

        try {
            $disk = Storage::disk('product_images');
            if (! $disk->exists($path)) {
                return ['card' => $fallback, 'modal' => $fallback, 'srcset' => null];
            }
            $original = $disk->url($path);
            $modified = $disk->lastModified($path);
            $bytes = $disk->size($path);
            $small = self::thumbnailPath($path, $modified, $bytes, 240);
            $large = self::thumbnailPath($path, $modified, $bytes, 480);
            $smallUrl = $disk->exists($small) ? $disk->url($small) : null;
            $largeUrl = $disk->exists($large) ? $disk->url($large) : null;

            return [
                'card' => $smallUrl ?? $original,
                'modal' => $largeUrl ?? $smallUrl ?? $original,
                'srcset' => $smallUrl && $largeUrl ? $smallUrl.' 240w, '.$largeUrl.' 480w' : null,
            ];
        } catch (Throwable) {
            return ['card' => $fallback, 'modal' => $fallback, 'srcset' => null];
        }
    }
}
