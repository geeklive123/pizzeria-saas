<?php

namespace App\Services;

use App\Actions\SaveCategoryAction;
use App\Models\Category;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CategoryCommercialPhoto
{
    public function save(Company $company, User $user, array $data, ?Category $category, SaveCategoryAction $action): Category
    {
        $file = $data['commercial_photo'] ?? null;
        $old = $category?->commercial_photo_path;
        $new = null;
        $disk = Storage::disk('commercial_media');
        if ($file) {
            $this->validateImage($file);
        }
        try {
            if ($file) {
                $new = 'company/'.$company->id.'/categories/'.Str::uuid().'.'.strtolower($file->getClientOriginalExtension());
                if ($disk->putFileAs(dirname($new), $file, basename($new)) === false || ! $disk->exists($new)) {
                    throw new \RuntimeException('Could not save photo.');
                }
            }
            $saved = DB::transaction(function () use ($company, $user, $data, $category, $action, $new): Category {
                $category = $action->execute($company, $user, $data, $category);
                if ($new || ! empty($data['remove_commercial_photo'])) {
                    $category->commercial_photo_path = $new;
                    $category->saveOrFail();
                }

                return $category;
            });
        } catch (Throwable $e) {
            if ($new && $disk->exists($new)) {
                $disk->delete($new);
            }
            throw $e;
        }
        if ($old && $old !== $saved->commercial_photo_path && preg_match('~^company/'.preg_quote((string) $company->id, '~').'/categories/[a-f0-9-]{36}\.(jpg|jpeg|png|webp)$~D', $old)
            && ! Category::query()->where('commercial_photo_path', $old)->exists()) {
            $disk->delete($old);
        }

        return $saved;
    }

    private function validateImage(UploadedFile $file): void
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $path = $file->getRealPath();
        $size = $path ? @getimagesize($path) : false;
        if (! $file->isValid() || ! isset($types[$ext]) || (new \finfo(FILEINFO_MIME_TYPE))->file($path) !== $types[$ext] || $file->getSize() > 5 * 1024 * 1024 || ! $size || $size[0] < 1 || $size[1] < 1 || $size[0] > 8000 || $size[1] > 8000 || $size[0] * $size[1] > 24000000 || ! function_exists('imagecreatefromstring')) {
            throw ValidationException::withMessages(['commercial_photo' => 'Archivo de imagen invalido o demasiado grande.']);
        }
        $image = @imagecreatefromstring(file_get_contents($path));
        if (! $image) {
            throw ValidationException::withMessages(['commercial_photo' => 'La imagen esta danada.']);
        }
        imagedestroy($image);
    }
}
