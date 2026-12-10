<?php

namespace Tests\Feature;

use App\Enums\ProductType;
use App\Models\Branch;
use App\Models\Category;
use App\Models\CommercialBanner;
use App\Models\Company;
use App\Models\Membership;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CommercialMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\IsolatedSqliteCommits;
use Tests\TestCase;

class StorefrontCommercialMediaTest extends TestCase
{
    use IsolatedSqliteCommits;

    private Company $company;

    private Branch $branch;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('commercial_media');
        $this->company = Company::factory()->create();
        $this->branch = Branch::factory()->for($this->company)->create();
        $this->category = Category::factory()->for($this->company)->create(['is_active' => true]);
        $product = Product::factory()->for($this->category)->create(['type' => ProductType::Pizza, 'is_active' => true]);
        ProductVariant::factory()->for($product)->create(['is_active' => true]);
        config()->set('storefront.default', ['company_id' => $this->company->id, 'branch_id' => $this->branch->id]);
        config()->set('storefront.visibility', ['category_names' => [], 'category_ulids' => [$this->category->ulid], 'product_names' => [], 'product_ulids' => []]);
    }

    private function banner(array $data = []): CommercialBanner
    {
        $company = $data['company_id'] ?? $this->company->id;
        $ext = ($data['media_type'] ?? 'image') === 'video' ? 'mp4' : 'jpg';
        $path = 'company/'.$company.'/'.Str::uuid().'.'.$ext;
        Storage::disk('commercial_media')->put($path, $ext === 'mp4' ? str_repeat('0123456789', 10) : 'test image');

        return CommercialBanner::create(array_merge(['company_id' => $company, 'placement' => 'home', 'media_type' => 'image', 'media_path' => $path, 'media_alt' => 'Test', 'title' => 'Banner test', 'is_active' => true, 'sort_order' => 0], $data));
    }

    public function test_storefront_filters_and_orders_banners_with_fallback(): void
    {
        $this->get(route('storefront.home'))->assertOk()->assertSee('Sabor artesanal en cada', false);
        $later = $this->banner(['title' => 'Segundo visible', 'sort_order' => 2]);
        $first = $this->banner(['title' => 'Primero visible', 'sort_order' => 1]);
        $this->banner(['title' => 'Oculto inactivo', 'is_active' => false]);
        $this->banner(['title' => 'Oculto futuro', 'starts_at' => now()->addHour()]);
        $this->banner(['title' => 'Oculto vencido', 'ends_at' => now()->subHour()]);
        $foreign = Company::factory()->create();
        $this->banner(['company_id' => $foreign->id, 'title' => 'Oculto ajeno']);
        $missing = $this->banner(['title' => 'Oculto archivo ausente']);
        Storage::disk('commercial_media')->delete($missing->media_path);
        $html = $this->get(route('storefront.home'))->assertOk()->assertSeeInOrder(['Primero visible', 'Segundo visible'])->assertDontSee('Oculto inactivo')->assertDontSee('Oculto futuro')->assertDontSee('Oculto vencido')->assertDontSee('Oculto ajeno')->assertDontSee('Oculto archivo ausente');
        $html->assertSee(route('storefront.commercial-media', [$first->ulid, 'media']), false)->assertSee(route('storefront.commercial-media', [$later->ulid, 'media']), false);
        $this->get(route('storefront.commercial-media', [$missing->ulid, 'media']))->assertNotFound();
    }

    public function test_public_media_enforces_context_validity_and_byte_ranges(): void
    {
        $poster = 'company/'.$this->company->id.'/'.Str::uuid().'.jpg';
        Storage::disk('commercial_media')->put($poster, 'poster');
        $video = $this->banner(['media_type' => 'video', 'poster_path' => $poster]);
        $url = route('storefront.commercial-media', [$video->ulid, 'media']);
        $response = $this->withHeaders(['Range' => 'bytes=10-19'])->get($url)->assertStatus(206)->assertHeader('Content-Range', 'bytes 10-19/100')->assertHeader('Content-Length', '10')->assertHeader('Content-Type', 'video/mp4');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        ob_start();
        $response->baseResponse->sendContent();
        $body = ob_get_clean();
        $this->assertSame('0123456789', $body);
        $this->flushHeaders();
        $this->get(route('storefront.commercial-media', [$video->ulid, 'poster']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/tienda/contenido/banner/'.$video->ulid.'/../../.env')->assertNotFound();
        $foreign = Company::factory()->create();
        $other = $this->banner(['company_id' => $foreign->id]);
        $this->get(route('storefront.commercial-media', [$other->ulid, 'media']))->assertNotFound();
        $video->update(['is_active' => false]);
        $this->get($url)->assertNotFound();
        $video->update(['is_active' => true, 'starts_at' => now()->addHour()]);
        $this->get($url)->assertNotFound();
        $video->update(['starts_at' => null, 'ends_at' => now()->subHour()]);
        $this->get($url)->assertNotFound();
    }

    public function test_inactive_video_is_deferred_and_hidden_categories_are_not_public(): void
    {
        $this->banner(['title' => 'First']);
        $poster = 'company/'.$this->company->id.'/'.Str::uuid().'.jpg';
        Storage::disk('commercial_media')->put($poster, 'poster');
        $video = $this->banner(['media_type' => 'video', 'poster_path' => $poster, 'sort_order' => 1]);
        $this->get(route('storefront.home'))->assertOk()->assertSee('data-video-src="'.route('storefront.commercial-media', [$video->ulid, 'media']).'"', false)->assertSee('preload="none"', false);
        $categoryBanner = $this->banner(['placement' => 'category', 'category_id' => $this->category->id]);
        config()->set('storefront.visibility.category_ulids', []);
        $this->get(route('storefront.commercial-media', [$categoryBanner->ulid, 'media']))->assertNotFound();
    }

    public function test_first_category_and_promotions_banner_is_used(): void
    {
        $first = $this->banner(['placement' => 'category', 'category_id' => $this->category->id, 'sort_order' => 1]);
        $second = $this->banner(['placement' => 'category', 'category_id' => $this->category->id, 'sort_order' => 2]);
        $promo = $this->banner(['placement' => 'promotions']);
        $response = $this->get(route('storefront.home'))->assertOk();
        $response->assertSee(route('storefront.commercial-media', [$first->ulid, 'media']), false)->assertDontSee(route('storefront.commercial-media', [$second->ulid, 'media']), false);
        $data = app(CommercialMedia::class)->storefront($this->company);
        $this->assertSame(route('storefront.commercial-media', [$promo->ulid, 'media']), $data['promotionsBannerUrl']);
    }

    public function test_category_photo_migration_is_reversible(): void
    {
        $migration = require database_path('migrations/2026_12_09_000002_add_commercial_photo_to_categories.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('categories', 'commercial_photo_path'));
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('categories', 'commercial_photo_path'));
    }

    public function test_category_photo_upload_replace_remove_and_company_isolation(): void
    {
        $owner = User::factory()->create();
        Membership::factory()->for($this->company)->for($owner)->owner()->create();
        $this->actingAs($owner)->withSession(['active_company_id' => $this->company->id, 'active_branch_id' => $this->branch->id]);
        Storage::fake('product_images');
        Storage::disk('product_images')->put('products/fallback.jpg', 'product photo');
        Product::query()->where('category_id', $this->category->id)->update(['image_path' => 'products/fallback.jpg']);
        $data = ['name' => $this->category->name, 'sort_order' => 1, 'is_active' => 1];
        $url = route('categories.update', $this->category->ulid);
        $this->put($url, $data + ['commercial_photo' => UploadedFile::fake()->image('photo.jpg')])->assertSessionHasNoErrors();
        $old = $this->category->fresh()->commercial_photo_path;
        Storage::disk('commercial_media')->assertExists($old);
        $photoUrl = route('storefront.category-photo', $this->category->ulid);
        $this->get(route('storefront.home'))->assertOk()->assertSee($photoUrl, false);
        $this->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get(route('categories.commercial-photo', $this->category->ulid))->assertOk();
        $this->put($url, $data + ['commercial_photo' => UploadedFile::fake()->image('photo.png')])->assertSessionHasNoErrors();
        $new = $this->category->fresh()->commercial_photo_path;
        $this->assertNotSame($old, $new);
        Storage::disk('commercial_media')->assertMissing($old);
        Category::saving(fn () => throw new RuntimeException('save failed'));
        try {
            $this->withoutExceptionHandling()->put($url, $data + ['commercial_photo' => UploadedFile::fake()->image('third.png')]);
            $this->fail('Expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame('save failed', $e->getMessage());
        } finally {
            Category::flushEventListeners();
        }
        Storage::disk('commercial_media')->assertExists($new);
        $this->assertSame($new, $this->category->fresh()->commercial_photo_path);
        $this->assertCount(1, Storage::disk('commercial_media')->allFiles());
        $this->withExceptionHandling()->put($url, $data + ['remove_commercial_photo' => 1])->assertSessionHasNoErrors();
        Storage::disk('commercial_media')->assertMissing($new);
        $this->get($photoUrl)->assertNotFound();
        $this->get(route('storefront.home'))->assertOk()->assertDontSee($photoUrl, false)->assertSee(Storage::disk('product_images')->url('products/fallback.jpg'), false);
        $foreign = Company::factory()->create();
        $other = Category::factory()->for($foreign)->create();
        $this->get(route('storefront.category-photo', $other->ulid))->assertNotFound();
        $this->put(route('categories.update', $other->ulid), $data + ['commercial_photo' => UploadedFile::fake()->image('x.jpg')])->assertNotFound();
    }
}
