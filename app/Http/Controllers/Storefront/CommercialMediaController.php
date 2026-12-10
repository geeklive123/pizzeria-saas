<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CommercialBanner;
use App\Services\CommercialMedia;
use App\Services\StorefrontVisibilityService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CommercialMediaController extends Controller
{
    public function banner(Request $request, string $banner, string $kind, CommercialMedia $media): BinaryFileResponse
    {
        $company = $request->attributes->get('storefrontCompany');
        $banner = CommercialBanner::query()->forCompany($company)->current()->with('category')->where('ulid', $banner)->firstOrFail();
        abort_unless($media->bannerAvailable($banner), 404);
        abort_if($kind === 'poster' && $banner->media_type !== 'video', 404);

        return $media->response($kind === 'poster' ? $banner->poster_path : $banner->media_path);
    }

    public function category(Request $request, string $category, CommercialMedia $media, StorefrontVisibilityService $visibility): BinaryFileResponse
    {
        $company = $request->attributes->get('storefrontCompany');
        $category = Category::query()->forCompany($company)->where('is_active', true)->where('ulid', $category)->firstOrFail();
        abort_unless($visibility->categoryIsVisible($category) && $media->available($category->commercial_photo_path, $company->id, 'category'), 404);

        return $media->response($category->commercial_photo_path);
    }
}
