<?php

namespace Tests\Feature;

use App\Enums\MembershipRole;
use App\Models\Branch;
use App\Models\Category;
use App\Models\CommercialBanner;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\IsolatedSqliteCommits;
use Tests\TestCase;

class CommercialBannerTest extends TestCase
{
    use IsolatedSqliteCommits;

    private Company $company;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('commercial_media');
        $this->company = Company::factory()->create();
        $this->branch = Branch::factory()->for($this->company)->create();
        $this->owner = User::factory()->create();
        Membership::factory()->for($this->company)->for($this->owner)->owner()->create();
        $this->asOwner();
    }

    private function asOwner(): void
    {
        $this->actingAs($this->owner)->withSession(['active_company_id' => $this->company->id, 'active_branch_id' => $this->branch->id]);
    }

    private function data(array $overrides = []): array
    {
        return array_merge(['placement' => 'home', 'media_type' => 'image', 'media_alt' => 'Pizza', 'title' => 'Oferta', 'sort_order' => 2, 'is_active' => 1], $overrides);
    }

    private function createBanner(): CommercialBanner
    {
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->image('banner.jpg', 200, 100)]))->assertRedirect(route('commercial-banners.index'));

        return CommercialBanner::query()->firstOrFail();
    }

    public function test_crud_toggle_and_media_preview(): void
    {
        $this->get(route('commercial-banners.create'))->assertOk();
        $banner = $this->createBanner();
        $this->assertSame($this->company->id, $banner->company_id);
        Storage::disk('commercial_media')->assertExists($banner->media_path);
        $this->get(route('commercial-banners.index'))->assertOk()->assertSee('Oferta');
        $this->get(route('commercial-banners.edit', $banner->ulid))->assertOk();
        $this->get(route('commercial-banners.media', [$banner->ulid, 'media']))->assertOk();
        $this->put(route('commercial-banners.update', $banner->ulid), $this->data(['title' => 'Nueva oferta', 'sort_order' => 5]))->assertRedirect();
        $this->assertSame('Nueva oferta', $banner->fresh()->title);
        $this->assertSame(5, $banner->fresh()->sort_order);
        $this->post(route('commercial-banners.toggle', $banner->ulid))->assertRedirect();
        $this->assertFalse($banner->fresh()->is_active);
        $path = $banner->media_path;
        $this->delete(route('commercial-banners.destroy', $banner->ulid))->assertRedirect();
        $this->assertDatabaseMissing('commercial_banners', ['id' => $banner->id]);
        Storage::disk('commercial_media')->assertMissing($path);
    }

    public function test_permissions_and_cross_company_access_are_enforced(): void
    {
        $banner = $this->createBanner();
        $other = Company::factory()->create();
        $otherBranch = Branch::factory()->for($other)->create();
        $otherUser = User::factory()->create();
        Membership::factory()->for($other)->for($otherUser)->owner()->create();
        $this->actingAs($otherUser)->withSession(['active_company_id' => $other->id, 'active_branch_id' => $otherBranch->id]);
        $this->get(route('commercial-banners.index'))->assertOk()->assertDontSee('Oferta');
        $this->get(route('commercial-banners.edit', $banner->ulid))->assertNotFound();
        $this->get(route('commercial-banners.media', [$banner->ulid, 'media']))->assertNotFound();
        $this->put(route('commercial-banners.update', $banner->ulid), $this->data())->assertNotFound();
        $this->post(route('commercial-banners.toggle', $banner->ulid))->assertNotFound();
        $this->delete(route('commercial-banners.destroy', $banner->ulid))->assertNotFound();
        Storage::disk('commercial_media')->assertExists($banner->media_path);
        $waiter = User::factory()->create();
        Membership::factory()->for($this->company)->for($waiter)->create(['role' => MembershipRole::Waiter]);
        $this->actingAs($waiter)->withSession(['active_company_id' => $this->company->id, 'active_branch_id' => $this->branch->id]);
        $this->get(route('commercial-banners.index'))->assertOk();
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->image('x.jpg')]))->assertForbidden();
        $this->delete(route('commercial-banners.destroy', $banner->ulid))->assertForbidden();
    }

    public function test_category_and_dangerous_uploads_and_destinations_are_rejected(): void
    {
        $foreign = Category::factory()->for(Company::factory()->create())->create();
        $this->post(route('commercial-banners.store'), $this->data(['placement' => 'category', 'category_id' => $foreign->id, 'media' => UploadedFile::fake()->image('x.jpg')]))->assertSessionHasErrors('category_id');
        $category = Category::factory()->for($this->company)->create();
        $this->post(route('commercial-banners.store'), $this->data(['placement' => 'category', 'category_id' => $category->id, 'media' => UploadedFile::fake()->image('x.jpg')]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('commercial_banners', ['company_id' => $this->company->id, 'category_id' => $category->id]);
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->createWithContent('bad.svg', '<svg onload="alert(1)"></svg>')]))->assertSessionHasErrors('media');
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->createWithContent('bad.jpg', '<?php echo 1;')]))->assertSessionHasErrors('media');
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->image('x.jpg')->size(5121)]))->assertSessionHasErrors('media');
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->image('x.jpg'), 'cta_label' => 'Abrir', 'cta_href' => 'javascript:alert(1)']))->assertSessionHasErrors('cta_href');
        $this->post(route('commercial-banners.store'), $this->data(['placement' => 'promotions', 'media_type' => 'video', 'media' => UploadedFile::fake()->create('x.mp4', 1, 'video/mp4')]))->assertSessionHasErrors('media_type');
    }

    public function test_replacement_is_saved_before_old_file_is_deleted_and_rolls_back_on_failure(): void
    {
        $banner = $this->createBanner();
        $old = $banner->media_path;
        $this->put(route('commercial-banners.update', $banner->ulid), $this->data(['media' => UploadedFile::fake()->image('new.png')]))->assertRedirect();
        $new = $banner->fresh()->media_path;
        $this->assertNotSame($old, $new);
        Storage::disk('commercial_media')->assertMissing($old);
        Storage::disk('commercial_media')->assertExists($new);
        CommercialBanner::saving(fn () => throw new RuntimeException('Simulated save failure'));
        try {
            $this->withoutExceptionHandling()->put(route('commercial-banners.update', $banner->ulid), $this->data(['media' => UploadedFile::fake()->image('another.png')]));
            $this->fail('Expected failure');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated save failure', $e->getMessage());
        } finally {
            CommercialBanner::flushEventListeners();
        }
        $this->assertSame($new, $banner->fresh()->media_path);
        Storage::disk('commercial_media')->assertExists($new);
        $this->assertCount(1, Storage::disk('commercial_media')->allFiles());
    }

    public function test_video_requires_home_poster_and_matching_mime_and_extension(): void
    {
        $truncated = hex2bin('00000018667479706d703432000000006d70343269736f6d');
        $video = $truncated.hex2bin('0000000c6d6f6f76000000000000000c6d64617400000000');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->createWithContent('truncated.mp4', $truncated), 'poster' => UploadedFile::fake()->image('cover.jpg')]))->assertSessionHasErrors('media');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->createWithContent('hero.mp4', $video)]))->assertSessionHasErrors('poster');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->createWithContent('hero.webm', $video), 'poster' => UploadedFile::fake()->image('cover.jpg')]))->assertSessionHasErrors('media');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->createWithContent('hero.mp4', $video), 'poster' => UploadedFile::fake()->image('cover.jpg')->size(2049)]))->assertSessionHasErrors('poster');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->create('hero.mp4', 15361, 'video/mp4'), 'poster' => UploadedFile::fake()->image('cover.jpg')]))->assertSessionHasErrors('media');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->createWithContent('hero.mp4', $video), 'poster' => UploadedFile::fake()->image('cover.jpg')]))->assertSessionHasNoErrors();
        $banner = CommercialBanner::query()->firstOrFail();
        $this->assertSame('video', $banner->media_type);
        Storage::disk('commercial_media')->assertExists($banner->media_path);
        Storage::disk('commercial_media')->assertExists($banner->poster_path);
    }

    public function test_webm_with_poster_is_accepted_and_corrupt_images_are_rejected(): void
    {
        $webm = hex2bin('1a45dfa39f4286810142f7810142f2810442f381084282847765626d18538067011f43b67500');
        $this->post(route('commercial-banners.store'), $this->data(['media_type' => 'video', 'media' => UploadedFile::fake()->createWithContent('hero.webm', $webm), 'poster' => UploadedFile::fake()->image('poster.png')]))->assertSessionHasNoErrors();
        $this->post(route('commercial-banners.store'), $this->data(['media' => UploadedFile::fake()->createWithContent('broken.png', hex2bin('89504e470d0a1a0a'))]))->assertSessionHasErrors('media');
    }

    public function test_banner_migration_is_reversible_on_isolated_test_database(): void
    {
        $migration = require database_path('migrations/2026_12_09_000001_create_commercial_banners_table.php');
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('commercial_banners'));
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('commercial_banners'));
    }

    public function test_shared_file_is_kept_until_last_reference_is_deleted(): void
    {
        $banner = $this->createBanner();
        $copy = $banner->replicate();
        $copy->save();
        $this->delete(route('commercial-banners.destroy', $banner->ulid))->assertRedirect();
        Storage::disk('commercial_media')->assertExists($copy->media_path);
        $this->delete(route('commercial-banners.destroy', $copy->ulid))->assertRedirect();
        Storage::disk('commercial_media')->assertMissing($copy->media_path);
    }

    public function test_only_end_date_is_allowed_and_invalid_date_order_is_rejected(): void
    {
        $banner = $this->createBanner();
        $this->put(route('commercial-banners.update', $banner->ulid), $this->data(['ends_at' => '2026-12-09T10:00']))->assertSessionHasNoErrors();
        $this->put(route('commercial-banners.update', $banner->ulid), $this->data(['starts_at' => '2026-12-10T10:00', 'ends_at' => '2026-12-09T10:00']))->assertSessionHasErrors('ends_at');
    }

    public function test_current_scope_and_deterministic_order(): void
    {
        $banner = $this->createBanner();
        $this->put(route('commercial-banners.update', $banner->ulid), $this->data(['starts_at' => '2026-12-09T09:00', 'ends_at' => '2026-12-09T10:00']))->assertSessionHasNoErrors();
        $this->assertSame('2026-12-09 13:00:00', $banner->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->travelTo(Carbon::parse('2026-12-09 13:30:00', 'UTC'));
        $second = $banner->fresh()->replicate();
        $second->save();
        $disabled = $banner->fresh()->replicate();
        $disabled->is_active = false;
        $disabled->save();
        $this->assertSame([$banner->id, $second->id], CommercialBanner::query()->forCompany($this->company)->current()->displayOrder()->pluck('id')->all());
        $this->travelTo(Carbon::parse('2026-12-09 14:01:00', 'UTC'));
        $this->assertSame(0, CommercialBanner::query()->forCompany($this->company)->current()->count());
        $this->travelBack();
    }
}
