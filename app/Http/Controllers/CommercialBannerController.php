<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\CommercialBanner;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class CommercialBannerController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', CommercialBanner::class);
        $banners = CommercialBanner::query()->forCompany($this->company())->with('category')->displayOrder()->paginate(20);

        return view('commercial-banners.index', compact('banners'));
    }

    public function create(): View
    {
        Gate::authorize('create', CommercialBanner::class);

        return $this->form(new CommercialBanner(['placement' => 'home', 'sort_order' => 0, 'is_active' => false]));
    }

    public function edit(string $banner): View
    {
        $banner = $this->banner($banner);
        Gate::authorize('update', $banner);

        return $this->form($banner);
    }

    private function form(CommercialBanner $banner): View
    {
        $categories = Category::query()->forCompany($this->company())->orderBy('sort_order')->orderBy('name')->get();

        return view('commercial-banners.form', compact('banner', 'categories'));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', CommercialBanner::class);
        $this->save($request, new CommercialBanner);

        return redirect()->route('commercial-banners.index')->with('success', 'Banner creado.');
    }

    public function update(Request $request, string $banner): RedirectResponse
    {
        $banner = $this->banner($banner);
        Gate::authorize('update', $banner);
        $this->save($request, $banner);

        return redirect()->route('commercial-banners.index')->with('success', 'Banner actualizado.');
    }

    public function toggle(string $banner): RedirectResponse
    {
        $banner = $this->banner($banner);
        Gate::authorize('update', $banner);
        $banner->update(['is_active' => ! $banner->is_active]);

        return back()->with('success', 'Estado actualizado.');
    }

    public function destroy(string $banner): RedirectResponse
    {
        $banner = $this->banner($banner);
        Gate::authorize('delete', $banner);
        $paths = [$banner->media_path, $banner->poster_path];
        $banner->delete();
        foreach ($paths as $path) {
            $this->deleteUnreferenced($path);
        }

        return redirect()->route('commercial-banners.index')->with('success', 'Banner eliminado.');
    }

    public function media(string $banner, string $kind): BinaryFileResponse
    {
        $banner = $this->banner($banner);
        Gate::authorize('view', $banner);
        $path = $kind === 'poster' ? $banner->poster_path : $banner->media_path;
        abort_unless($this->ownedPath($path) && Storage::disk('commercial_media')->exists($path), 404);

        return response()->file(Storage::disk('commercial_media')->path($path), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    private function banner(string $ulid): CommercialBanner
    {
        return CommercialBanner::query()->forCompany($this->company())->where('ulid', $ulid)->firstOrFail();
    }

    private function save(Request $request, CommercialBanner $banner): void
    {
        $data = $request->validate([
            'placement' => ['required', Rule::in(['home', 'promotions', 'category'])],
            'category_id' => ['nullable', 'required_if:placement,category', 'integer', Rule::exists('categories', 'id')->where('company_id', $this->company()->id)],
            'media_type' => ['required', Rule::in(['image', 'video'])],
            'media' => [$banner->exists ? 'nullable' : 'required', 'file', 'max:15360'],
            'poster' => ['nullable', 'file', 'max:2048'],
            'media_alt' => ['required', 'string', 'max:255'],
            'badge' => ['nullable', 'string', 'max:255'], 'title' => ['nullable', 'string', 'max:255'],
            'subtitle' => ['nullable', 'string', 'max:255'], 'cta_label' => ['nullable', 'string', 'max:255', 'required_with:cta_href'],
            'cta_href' => ['nullable', 'string', 'max:255', 'required_with:cta_label', 'regex:~^(?:/tienda(?:/(?:menu|promociones|ubicacion))?(?:#[a-z0-9-]+)?|#[a-z0-9-]+)$~D'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:1000000'], 'is_active' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\\TH:i'], 'ends_at' => ['nullable', 'date_format:Y-m-d\\TH:i', 'after_or_equal:starts_at'],
        ]);
        if ($data['media_type'] === 'video' && $data['placement'] !== 'home') {
            throw ValidationException::withMessages(['media_type' => 'Los videos solo se permiten en Inicio.']);
        }
        if ($banner->exists && $banner->media_type !== $data['media_type'] && ! $request->hasFile('media')) {
            throw ValidationException::withMessages(['media' => 'Sube un archivo al cambiar el tipo de contenido.']);
        }
        if ($data['media_type'] === 'video' && ! $request->hasFile('poster') && ! ($banner->exists && $banner->media_type === 'video' && $banner->poster_path)) {
            throw ValidationException::withMessages(['poster' => 'La portada es obligatoria para videos.']);
        }
        if ($request->hasFile('poster') && $data['media_type'] !== 'video') {
            throw ValidationException::withMessages(['poster' => 'La portada solo se usa para videos.']);
        }
        if ($request->hasFile('media')) {
            $this->validateUpload($request->file('media'), $data['media_type'], 'media');
        }
        if ($request->hasFile('poster')) {
            $this->validateUpload($request->file('poster'), 'poster', 'poster');
        }

        $disk = Storage::disk('commercial_media');
        $newPaths = [];
        $oldPaths = [$banner->media_path, $banner->poster_path];
        try {
            foreach (['media', 'poster'] as $field) {
                if ($request->hasFile($field)) {
                    $file = $request->file($field);
                    $ext = strtolower($file->getClientOriginalExtension());
                    $path = 'company/'.$this->company()->id.'/'.Str::uuid().'.'.$ext;
                    $newPaths[] = $path;
                    if ($disk->putFileAs(dirname($path), $file, basename($path)) === false || ! $disk->exists($path)) {
                        throw new \RuntimeException('No se pudo guardar el archivo comercial.');
                    }
                    $data[$field.'_path'] = $path;
                }
            }
            if ($data['media_type'] === 'image') {
                $data['poster_path'] = null;
            }
            unset($data['media'], $data['poster']);
            $data['company_id'] = $this->company()->id;
            $data['category_id'] = $data['placement'] === 'category' ? $data['category_id'] : null;
            $data['is_active'] = $request->boolean('is_active');
            foreach (['starts_at', 'ends_at'] as $date) {
                $data[$date] = empty($data[$date]) ? null : Carbon::createFromFormat('Y-m-d\TH:i', $data[$date], config('reports.timezone', 'America/La_Paz'))->utc();
            }
            DB::transaction(function () use ($banner, $data): void {
                $banner->fill($data)->saveOrFail();
            });
        } catch (Throwable $e) {
            foreach ($newPaths as $path) {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }
            throw $e;
        }
        foreach ($oldPaths as $path) {
            $this->deleteUnreferenced($path);
        }
    }

    private function validateUpload(UploadedFile $file, string $type, string $field): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());
        $allowed = $type === 'video' ? ['mp4' => 'video/mp4', 'webm' => 'video/webm'] : ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $max = $type === 'video' ? 15 * 1024 * 1024 : ($type === 'poster' ? 2 * 1024 * 1024 : 5 * 1024 * 1024);
        if (! $file->isValid() || ! isset($allowed[$ext]) || $allowed[$ext] !== $mime || $file->getSize() > $max) {
            throw ValidationException::withMessages([$field => 'Archivo no permitido, inválido o demasiado grande.']);
        }
        if ($type === 'video' && ! $this->validVideoContainer($file->getRealPath(), $ext)) {
            throw ValidationException::withMessages([$field => 'El contenedor del video está incompleto o es inválido.']);
        }
        if ($type !== 'video') {
            $size = @getimagesize($file->getRealPath());
            if (! $size || $size[0] < 1 || $size[1] < 1 || $size[0] > 8000 || $size[1] > 8000 || $size[0] * $size[1] > 24000000 || ! function_exists('imagecreatefromstring')) {
                throw ValidationException::withMessages([$field => 'Imagen inválida o dimensiones no permitidas.']);
            }
            $image = @imagecreatefromstring(file_get_contents($file->getRealPath()));
            if (! $image) {
                throw ValidationException::withMessages([$field => 'La imagen está dañada.']);
            }
            imagedestroy($image);
        }
    }

    /** Basic container checks, not a substitute for decoding the complete video. */
    private function validVideoContainer(string $path, string $extension): bool
    {
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return false;
        }
        if ($extension === 'webm') {
            return str_starts_with($bytes, "\x1a\x45\xdf\xa3")
                && str_contains(substr($bytes, 0, 4096), 'webm')
                && str_contains($bytes, "\x18\x53\x80\x67")
                && str_contains($bytes, "\x1f\x43\xb6\x75");
        }
        $length = strlen($bytes);
        $offset = 0;
        $found = [];
        while ($offset + 8 <= $length) {
            $size = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            $header = 8;
            if ($size === 1) {
                if ($offset + 16 > $length) {
                    return false;
                }
                $parts = unpack('Nhigh/Nlow', substr($bytes, $offset + 8, 8));
                if ($parts['high'] !== 0) {
                    return false;
                }
                $size = $parts['low'];
                $header = 16;
            } elseif ($size === 0) {
                $size = $length - $offset;
            }
            if ($size < $header || $offset + $size > $length) {
                return false;
            }
            if (in_array($type, ['ftyp', 'moov', 'mdat'], true) && $size > $header) {
                $found[$type] = true;
            }
            $offset += $size;
        }

        return $offset === $length && isset($found['ftyp'], $found['moov'], $found['mdat']);
    }

    private function ownedPath(?string $path): bool
    {
        return is_string($path) && (bool) preg_match('~^company/'.preg_quote((string) $this->company()->id, '~').'/[a-f0-9-]{36}\.(?:jpg|jpeg|png|webp|mp4|webm)$~D', $path);
    }

    private function deleteUnreferenced(?string $path): void
    {
        if (! $this->ownedPath($path)) {
            return;
        }
        if (CommercialBanner::query()->where(fn ($q) => $q->where('media_path', $path)->orWhere('poster_path', $path))->exists()) {
            return;
        }
        Storage::disk('commercial_media')->delete($path);
    }
}
