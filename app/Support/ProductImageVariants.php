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
