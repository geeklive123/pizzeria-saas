<?php

namespace Tests\Feature;

use App\Support\ProductImageVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PosProductImagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_image_variants_use_existing_files_and_missing_images_use_placeholder(): void
    {
        Storage::fake('product_images');
        $disk = Storage::disk('product_images');
        $disk->put('pizza.jpg', 'original');
        $modified = $disk->lastModified('pizza.jpg');
        $bytes = $disk->size('pizza.jpg');
        $small = ProductImageVariants::thumbnailPath('pizza.jpg', $modified, $bytes, 240);
        $large = ProductImageVariants::thumbnailPath('pizza.jpg', $modified, $bytes, 480);
        $disk->put($small, 'small');
        $disk->put($large, 'large');
        $resolver = new ProductImageVariants;

        $resolved = $resolver->resolve('pizza.jpg');
        $this->assertSame($disk->url($small), $resolved['card']);
        $this->assertSame($disk->url($large), $resolved['modal']);
        $this->assertStringContainsString('240w', $resolved['srcset']);
        $this->assertStringContainsString('480w', $resolved['srcset']);
        $this->assertStringEndsWith('/images/product-placeholder.svg', $resolver->resolve(null)['card']);
        $this->assertStringEndsWith('/images/product-placeholder.svg', $resolver->resolve('missing.jpg')['modal']);
        $disk->assertExists('pizza.jpg');
    }

    public function test_original_is_reused_when_thumbnails_have_not_been_generated(): void
    {
        Storage::fake('product_images');
        $disk = Storage::disk('product_images');
        $disk->put('pizza.png', 'original');
        $resolved = (new ProductImageVariants)->resolve('pizza.png');
        $this->assertSame($disk->url('pizza.png'), $resolved['card']);
        $this->assertSame($disk->url('pizza.png'), $resolved['modal']);
        $this->assertNull($resolved['srcset']);
    }
}
