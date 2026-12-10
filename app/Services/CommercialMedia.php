<?php

namespace App\Services;

use App\Models\CommercialBanner;
use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class CommercialMedia
{
    public function __construct(private readonly StorefrontVisibilityService $visibility) {}

    public function available(?string $path, int $companyId, string $kind): bool
    {
        $extensions = $kind === 'video' ? 'mp4|webm' : 'jpg|jpeg|png|webp';
        $pattern = '~^company/'.preg_quote((string) $companyId, '~').'/'.($kind === 'category' ? 'categories/' : '').'[a-f0-9-]{36}\.('.$extensions.')$~D';
        if (! is_string($path) || ! preg_match($pattern, $path)) {
            return false;
        }
        try {
            $disk = Storage::disk('commercial_media');
            $root = realpath($disk->path(''));
            $real = realpath($disk->path($path));

            return $root !== false && $real !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR) && is_file($real) && is_readable($real);
        } catch (Throwable) {
            return false;
        }
    }

    public function bannerAvailable(CommercialBanner $banner): bool
    {
        if (! in_array($banner->placement, ['home', 'promotions', 'category'], true)) {
            return false;
        }
        if ($banner->placement !== 'home' && $banner->media_type !== 'image') {
            return false;
        }
        if (! in_array($banner->media_type, ['image', 'video'], true)) {
            return false;
        }
        if ($banner->placement === 'category' && (! $banner->category || (int) $banner->category->company_id !== (int) $banner->company_id || ! $banner->category->is_active || ! $this->visibility->categoryIsVisible($banner->category))) {
            return false;
        }
        if ($banner->placement !== 'category' && $banner->category_id !== null) {
            return false;
        }

        return $this->available($banner->media_path, $banner->company_id, $banner->media_type)
            && ($banner->media_type !== 'video' || $this->available($banner->poster_path, $banner->company_id, 'image'));
    }

    public function response(string $path): BinaryFileResponse
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'mp4' => 'video/mp4', 'webm' => 'video/webm'];

        return response()->file(Storage::disk('commercial_media')->path($path), [
            'Content-Type' => $types[$extension], 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private, max-age=0', 'Accept-Ranges' => 'bytes',
        ]);
    }

    public function storefront(Company $company): array
    {
        $home = [];
        $categories = [];
        $promotions = null;
        $banners = CommercialBanner::query()->forCompany($company)->current()->with('category')->displayOrder()->get();
        foreach ($banners as $banner) {
            if (! $this->bannerAvailable($banner)) {
                continue;
            }
            $url = route('storefront.commercial-media', [$banner->ulid, 'media']);
            if ($banner->placement === 'home') {
                $href = $banner->cta_href;
                $slug = $href && preg_match('~^(?:/tienda)?#([a-z0-9-]+)$~D', $href, $matches) ? $matches[1] : null;
                $home[] = ['media_type' => $banner->media_type, 'media_url' => $url,
                    'poster_url' => $banner->media_type === 'video' ? route('storefront.commercial-media', [$banner->ulid, 'poster']) : null,
                    'media_alt' => $banner->media_alt, 'badge' => $banner->badge, 'title' => $banner->title,
                    'subtitle' => $banner->subtitle, 'cta_label' => $banner->cta_label, 'cta_href' => $href, 'cta_slug' => $slug];
            } elseif ($banner->placement === 'promotions') {
                $promotions ??= $url;
            } else {
                $categories[$banner->category_id] ??= $url;
            }
        }

        return ['banners' => $home ?: null, 'categoryBanners' => $categories, 'promotionsBannerUrl' => $promotions];
    }
}
