<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Services\ProductImageOptimizer;
use App\Support\ProductImageVariants;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ProductImageOptimizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('product_images');
        if (! app(ProductImageOptimizer::class)->supported()) {
            $this->markTestSkipped('GD WebP not available');
        }
    }

    private function image(string $path, int $width, int $height, bool $transparent = false): void
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $color = imagecolorallocatealpha($image, 200, 30, 20, $transparent ? 127 : 0);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $data = ob_get_clean();
        imagedestroy($image);
        Storage::disk('product_images')->put($path, $data);
    }

    public function test_generates_proportional_webp_and_preserves_transparency_without_modifying_original(): void
    {
        $this->image('pizza.png', 1200, 600, true);
        $disk = Storage::disk('product_images');
        $original = $disk->get('pizza.png');
        $modified = $disk->lastModified('pizza.png');
        $bytes = $disk->size('pizza.png');
        $result = app(ProductImageOptimizer::class)->optimize('pizza.png');
        foreach ([480, 800] as $width) {
            $path = ProductImageVariants::storefrontPath('pizza.png', $modified, $bytes, $width);
            $disk->assertExists($path);
            $size = getimagesize($disk->path($path));
            $this->assertSame([$width, $width / 2], [$size[0], $size[1]]);
            $this->assertSame('image/webp', $size['mime']);
            $img = imagecreatefromwebp($disk->path($path));
            $this->assertSame(127, (imagecolorat($img, 0, 0) >> 24) & 0x7F);
            imagedestroy($img);
            $this->assertFalse($result['variants'][$width]['existed']);
        }
        $this->assertSame($original, $disk->get('pizza.png'));
        $srcset = (new ProductImageVariants)->storefront('pizza.png')['srcset'];
        $this->assertStringContainsString('480w', $srcset);
        $this->assertStringContainsString('800w', $srcset);
        $this->assertTrue(app(ProductImageOptimizer::class)->optimize('pizza.png')['variants'][480]['existed']);
    }

    public function test_jpeg_exif_orientation_is_applied_without_exif_extension(): void
    {
        $image = imagecreatetruecolor(100, 50);
        $red = imagecolorallocate($image, 255, 0, 0);
        $blue = imagecolorallocate($image, 0, 0, 255);
        imagefilledrectangle($image, 0, 0, 49, 49, $red);
        imagefilledrectangle($image, 50, 0, 99, 49, $blue);
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        $exif = "Exif\x00\x00".'II'.pack('v', 42).pack('V', 8).pack('v', 1).pack('v', 0x0112).pack('v', 3).pack('V', 1).pack('v', 6)."\x00\x00".pack('V', 0);
        $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $disk = Storage::disk('product_images');
        $disk->put('rotated.jpg', $jpeg);
        app(ProductImageOptimizer::class)->optimize('rotated.jpg');
        $target = ProductImageVariants::storefrontPath('rotated.jpg', $disk->lastModified('rotated.jpg'), $disk->size('rotated.jpg'), 480);
        $webp = imagecreatefromwebp($disk->path($target));
        $this->assertSame([50, 100], [imagesx($webp), imagesy($webp)]);
        $top = imagecolorat($webp, 25, 10);
        $bottom = imagecolorat($webp, 25, 90);
        $this->assertGreaterThan($top & 255, ($top >> 16) & 255);
        $this->assertGreaterThan(($bottom >> 16) & 255, $bottom & 255);
        $this->assertSame($jpeg, $disk->get('rotated.jpg'));
        imagedestroy($webp);
    }

    public function test_small_images_are_not_upscaled_and_fallback_is_original(): void
    {
        $this->image('small.png', 120, 80);
        $disk = Storage::disk('product_images');
        $resolver = new ProductImageVariants;
        $this->assertNull($resolver->storefront('small.png')['srcset']);
        $this->assertNull($resolver->storefront('missing.png')['srcset']);
        app(ProductImageOptimizer::class)->optimize('small.png');
        foreach ([480, 800] as $width) {
            $path = ProductImageVariants::storefrontPath('small.png', $disk->lastModified('small.png'), $disk->size('small.png'), $width);
            $this->assertSame([120, 80], array_slice(getimagesize($disk->path($path)), 0, 2));
        }
        $this->assertStringContainsString('120w', $resolver->storefront('small.png')['srcset']);
        $this->assertStringNotContainsString('480w', $resolver->storefront('small.png')['srcset']);
    }

    public function test_command_dry_run_company_isolation_idempotence_and_individual_failures(): void
    {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $this->image('one.png', 1000, 500);
        $this->image('other.png', 1000, 500);
        Product::factory()->for($company)->create(['image_path' => 'one.png']);
        Product::factory()->for($other)->create(['image_path' => 'other.png']);
        $disk = Storage::disk('product_images');
        $before = $disk->allFiles();
        $this->artisan('products:optimize-images', ['--company' => $company->ulid, '--dry-run' => true])->expectsOutputToContain('simulado')->assertExitCode(0);
        $this->assertEqualsCanonicalizing($before, $disk->allFiles());
        $this->artisan('products:optimize-images', ['--company' => $company->ulid])->assertExitCode(0);
        $mine = ProductImageVariants::storefrontPath('one.png', $disk->lastModified('one.png'), $disk->size('one.png'), 480);
        $theirs = ProductImageVariants::storefrontPath('other.png', $disk->lastModified('other.png'), $disk->size('other.png'), 480);
        $disk->assertExists($mine);
        $disk->assertMissing($theirs);
        $content = $disk->get($mine);
        $this->artisan('products:optimize-images', ['--company' => (string) $company->id])->expectsOutputToContain('existente')->assertExitCode(0);
        $this->assertSame($content, $disk->get($mine));
        Product::factory()->for($company)->create(['image_path' => 'missing.jpg']);
        $disk->put('bad.jpg', 'bad');
        Product::factory()->for($company)->create(['image_path' => 'bad.jpg']);
        $this->artisan('products:optimize-images', ['--company' => $company->ulid])->expectsOutputToContain('errores: 2')->assertExitCode(1);
        $disk->assertExists('one.png');
        $disk->assertExists('bad.jpg');
        $disk->assertExists($mine);
        $this->artisan('products:optimize-images')->assertExitCode(1);
    }

    public function test_color_profile_images_keep_the_original(): void
    {
        $this->image('profile.png', 120, 80);
        $disk = Storage::disk('product_images');
        $original = $disk->get('profile.png').'iCCP';
        $disk->put('profile.png', $original);
        try {
            app(ProductImageOptimizer::class)->optimize('profile.png');
            $this->fail('Expected color profile fallback');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('perfil de color', $e->getMessage());
        }
        $this->assertSame($original, $disk->get('profile.png'));
        $this->assertNull((new ProductImageVariants)->storefront('profile.png')['srcset']);
    }

    public function test_variants_that_are_not_smaller_are_not_published(): void
    {
        $image = imagecreatetruecolor(20, 20);
        imagefill($image, 0, 0, imagecolorallocate($image, 10, 70, 140));
        ob_start();
        imagewebp($image, null, 0);
        $original = ob_get_clean();
        imagedestroy($image);
        $disk = Storage::disk('product_images');
        $disk->put('compact.webp', $original);
        $result = app(ProductImageOptimizer::class)->optimize('compact.webp');
        $this->assertTrue($result['variants'][480]['skipped']);
        $this->assertTrue($result['variants'][800]['skipped']);
        $this->assertNull((new ProductImageVariants)->storefront('compact.webp')['srcset']);
        $this->assertSame($original, $disk->get('compact.webp'));
    }

    public function test_invalid_variants_are_repaired_and_original_is_available_when_webp_is_unavailable(): void
    {
        $this->image('photo.png', 600, 400);
        $disk = Storage::disk('product_images');
        $target = ProductImageVariants::storefrontPath('photo.png', $disk->lastModified('photo.png'), $disk->size('photo.png'), 480);
        $disk->put($target, 'incomplete');
        $result = app(ProductImageOptimizer::class)->optimize('photo.png');
        $this->assertFalse($result['variants'][480]['existed']);
        $this->assertSame('image/webp', getimagesize($disk->path($target))['mime']);
        $unavailable = new class extends ProductImageOptimizer
        {
            public function supported(): bool
            {
                return false;
            }
        };
        try {
            $unavailable->optimize('photo.png');
            $this->fail('Expected unavailable WebP');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('WebP', $e->getMessage());
        }
        $disk->assertExists('photo.png');
    }

    public function test_storefront_partial_uses_srcset_and_original_as_fallback(): void
    {
        $this->image('store.png', 1200, 600);
        $product = Product::factory()->create(['image_path' => 'store.png']);
        app(ProductImageOptimizer::class)->optimize('store.png');
        $html = view('storefront.partials.product-image', compact('product'))->render();
        $this->assertStringContainsString('srcset=', $html);
        $this->assertStringContainsString('480w', $html);
        $this->assertStringContainsString('800w', $html);
        $this->assertStringContainsString('sizes=', $html);
        $this->assertStringContainsString($product->image_url, $html);
        $this->assertStringContainsString("this.removeAttribute('srcset')", $html);
    }

    public function test_storefront_variant_names_change_after_photo_replacement(): void
    {
        $this->image('old.png', 900, 600);
        $this->image('new.png', 900, 600);
        $disk = Storage::disk('product_images');
        app(ProductImageOptimizer::class)->optimize('old.png');
        app(ProductImageOptimizer::class)->optimize('new.png');
        $old = ProductImageVariants::storefrontPath('old.png', $disk->lastModified('old.png'), $disk->size('old.png'), 480);
        $new = ProductImageVariants::storefrontPath('new.png', $disk->lastModified('new.png'), $disk->size('new.png'), 480);
        $this->assertNotSame($old, $new);
        $disk->assertExists('old.png');
        $disk->assertExists('new.png');
    }
}
