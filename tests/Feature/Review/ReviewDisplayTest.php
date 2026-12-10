<?php

namespace Tests\Feature\Review;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Catalog\Domain\Models\Product;
use Modules\Identity\Domain\Models\User;
use Modules\ProductReviewAI\Domain\Enums\DraftStatus;
use Modules\ProductReviewAI\Domain\Models\AiGeneratedReview;
use Modules\ProductReviewAI\Domain\Models\AiReviewGeneration;
use Modules\ProductReviewAI\Infrastructure\Persistence\Seeders\ProductReviewAIPermissionsSeeder;
use Modules\Review\Domain\Contracts\ReviewManagerInterface;
use Modules\Review\Domain\Models\Review;
use Tests\TestCase;

/**
 * Public/admin display of reviews: non-empty author name, AI source flag, and
 * the display date (`published_at`) that spreads out AI batches while the real
 * `created_at` stays for audit.
 */
class ReviewDisplayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentityRolesAndPermissions();
        $this->seedReviewPermissions();
        $this->seed(ProductReviewAIPermissionsSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    private function createProduct(?Carbon $createdAt = null): Product
    {
        $product = Product::create([
            'title' => 'محصول',
            'slug' => 'p-'.bin2hex(random_bytes(4)),
            'status' => 'published',
        ]);

        if ($createdAt !== null) {
            DB::table('products')->where('id', $product->id)->update(['created_at' => $createdAt]);
        }

        return $product;
    }

    /** @return list<AiGeneratedReview> one generation (batch) with $count pending drafts */
    private function batch(Product $product, int $count): array
    {
        $generation = AiReviewGeneration::query()->create([
            'product_id' => $product->id,
            'model' => 'deepseek-v4.1-flash',
            'count_requested' => $count,
            'status' => 'completed',
        ]);

        $drafts = [];
        for ($i = 1; $i <= $count; $i++) {
            $drafts[] = AiGeneratedReview::query()->create([
                'generation_id' => $generation->id,
                'product_id' => $product->id,
                'name' => "کاربر هوش {$i}",
                'rating' => ($i % 5) + 1,
                'title' => 'عنوان',
                'body' => "متن نظر {$i}",
                'status' => DraftStatus::Pending->value,
            ]);
        }

        return $drafts;
    }

    /** @return list<Review> */
    private function approveAll(array $drafts): array
    {
        $this->actingAsAdmin();

        foreach ($drafts as $draft) {
            $this->postJson("/api/v1/admin/ai-reviews/{$draft->id}/approve")->assertOk();
        }

        return array_map(
            fn (AiGeneratedReview $d) => Review::query()->findOrFail($d->refresh()->published_review_id),
            $drafts,
        );
    }

    private function customerReview(Product $product, User $user, array $attributes = []): Review
    {
        return Review::query()->create(array_merge([
            'subject_type' => 'product',
            'subject_id' => $product->id,
            'user_id' => $user->id,
            'rating' => null,
            'body' => 'نظر مشتری',
            'verified_purchase' => false,
            'status' => 'approved',
        ], $attributes));
    }

    private function publicList(Product $product, string $query = ''): array
    {
        return $this->getJson("/api/v1/reviews?subject_type=product&subject_id={$product->id}{$query}")
            ->assertOk()
            ->json('data');
    }

    // ── Author name + source ──────────────────────────────────────────────────

    /** @test */
    public function a_customer_review_shows_the_customers_full_name_and_customer_source(): void
    {
        $product = $this->createProduct();
        $user = User::factory()->create(['name' => 'علی', 'last_name' => 'رضایی']);
        $this->customerReview($product, $user);

        $row = $this->publicList($product)[0];

        $this->assertSame('علی رضایی', $row['author_name']);
        $this->assertSame('customer', $row['source']);
        $this->assertFalse($row['is_ai_generated']);
        $this->assertArrayNotHasKey('user_id', $row);
    }

    /** @test */
    public function a_customer_without_a_name_gets_the_configured_fallback(): void
    {
        config(['review.fallback_author_name' => 'کاربر فروشگاه']);
        $product = $this->createProduct();
        $user = User::factory()->create(['name' => null, 'last_name' => null]);
        $this->customerReview($product, $user);

        $this->assertSame('کاربر فروشگاه', $this->publicList($product)[0]['author_name']);
    }

    /** @test */
    public function an_ai_review_shows_its_persona_name_and_ai_source(): void
    {
        $product = $this->createProduct(now()->subDays(200));
        $this->approveAll($this->batch($product, 1));

        $row = $this->publicList($product)[0];

        $this->assertSame('کاربر هوش 1', $row['author_name']);
        $this->assertSame('ai', $row['source']);
        $this->assertTrue($row['is_ai_generated']);
    }

    /** @test */
    public function every_public_review_has_a_non_empty_author_name(): void
    {
        $product = $this->createProduct(now()->subDays(200));
        $this->customerReview($product, User::factory()->create(['name' => 'مریم', 'last_name' => null]));
        $this->customerReview($product, User::factory()->create(['name' => '', 'last_name' => '']));
        $this->approveAll($this->batch($product, 3));

        $rows = $this->publicList($product);

        $this->assertCount(5, $rows);
        foreach ($rows as $row) {
            $this->assertNotSame('', trim((string) $row['author_name']));
        }
    }

    // ── Display date ──────────────────────────────────────────────────────────

    /** @test */
    public function ai_display_dates_fall_inside_the_window_and_differ_by_minute_within_a_batch(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        $product = $this->createProduct(now()->subDays(365));

        $reviews = $this->approveAll($this->batch($product, 8));

        $minutes = [];
        foreach ($reviews as $review) {
            $this->assertTrue($review->published_at->betweenIncluded(now()->subDays(60), now()), "out of window: {$review->published_at}");
            $minutes[] = $review->published_at->format('Y-m-d H:i');
            // Real creation time is kept for audit.
            $this->assertTrue($review->created_at->equalTo(now()));
        }

        $this->assertCount(8, array_unique($minutes), 'two AI reviews of one batch share a minute');
    }

    /** @test */
    public function the_display_window_is_configurable(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        config(['review.ai_display_date_window_days' => 3]);
        $product = $this->createProduct(now()->subDays(365));

        foreach ($this->approveAll($this->batch($product, 5)) as $review) {
            $this->assertTrue($review->published_at->betweenIncluded(now()->subDays(3), now()));
        }
    }

    /** @test */
    public function an_ai_display_date_is_never_before_the_product_was_created(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        $createdAt = now()->subDays(2);
        $product = $this->createProduct($createdAt);

        foreach ($this->approveAll($this->batch($product, 5)) as $review) {
            $this->assertTrue($review->published_at->betweenIncluded($createdAt, now()));
        }
    }

    /** @test */
    public function the_public_response_shows_the_display_date_not_the_real_creation_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        $product = $this->createProduct(now()->subDays(365));
        [$review] = $this->approveAll($this->batch($product, 1));

        $row = $this->publicList($product)[0];

        $this->assertSame($review->published_at->toISOString(), $row['published_at']);
        $this->assertSame($review->published_at->toISOString(), $row['created_at']);
    }

    /** @test */
    public function public_newest_sort_follows_the_display_date(): void
    {
        $product = $this->createProduct();
        $user = fn () => User::factory()->create(['name' => 'x']);
        // Inserted in id order old → new, but display dates in a different order.
        $middle = $this->customerReview($product, $user(), ['published_at' => now()->subDays(10)]);
        $newest = $this->customerReview($product, $user(), ['published_at' => now()->subDay()]);
        $oldest = $this->customerReview($product, $user(), ['published_at' => now()->subDays(30)]);

        $ids = array_column($this->publicList($product), 'id');

        $this->assertSame([$newest->uuid, $middle->uuid, $oldest->uuid], $ids);
    }

    /** @test */
    public function a_customer_reviews_display_date_is_its_real_date_and_survives_edits(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:30:00'));
        $user = $this->actingAsCustomer();
        $product = $this->createProduct();

        $uuid = $this->postJson('/api/v1/reviews', [
            'subject_type' => 'product',
            'subject_id' => $product->id,
            'body' => 'اولین نظر',
        ])->assertCreated()->json('id');

        $review = Review::query()->where('uuid', $uuid)->firstOrFail();
        $this->assertTrue($review->published_at->equalTo($review->created_at));
        $this->assertTrue($review->published_at->equalTo(now()));

        Carbon::setTestNow(Carbon::parse('2026-12-05 18:00:00'));
        $this->patchJson("/api/v1/reviews/{$uuid}", ['body' => 'ویرایش شده'])->assertOk();

        $this->assertTrue($review->refresh()->published_at->equalTo(Carbon::parse('2026-12-01 09:30:00')));
        $this->assertSame($user->id, (int) $review->user_id);
    }

    // ── Admin ─────────────────────────────────────────────────────────────────

    /** @test */
    public function the_admin_index_shows_the_real_created_at_display_date_and_source(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        $product = $this->createProduct(now()->subDays(365));
        [$review] = $this->approveAll($this->batch($product, 1));

        $rows = collect($this->getJson('/api/v1/admin/reviews')->assertOk()->json('data'));
        $row = $rows->firstWhere('id', $review->uuid);

        $this->assertSame(now()->toISOString(), $row['created_at']);
        $this->assertSame($review->published_at->toISOString(), $row['published_at']);
        $this->assertNotSame($row['created_at'], $row['published_at']);
        $this->assertSame('ai', $row['source']);
        $this->assertSame($review->ai_generation_id, $row['ai_generation_id']);
        $this->assertNull($row['user_id']);
    }

    /** @test */
    public function admin_moderation_responses_use_the_admin_shape(): void
    {
        $product = $this->createProduct();
        $review = $this->customerReview($product, User::factory()->create(), ['status' => 'pending']);
        $this->actingAsAdmin();

        $this->patchJson("/api/v1/admin/reviews/{$review->uuid}/status", ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('source', 'customer')
            ->assertJsonPath('user_id', $review->user_id)
            ->assertJsonPath('created_at', $review->created_at->toISOString());
    }

    /** @test */
    public function re_moderating_an_ai_review_keeps_its_display_date(): void
    {
        $product = $this->createProduct(now()->subDays(365));
        [$review] = $this->approveAll($this->batch($product, 1));
        $before = $review->published_at->toISOString();

        $this->patchJson("/api/v1/admin/reviews/{$review->uuid}/status", ['status' => 'rejected'])->assertOk();
        $this->patchJson("/api/v1/admin/reviews/{$review->uuid}/status", ['status' => 'approved'])->assertOk();

        $this->assertSame($before, $review->refresh()->published_at->toISOString());
    }

    // ── Aggregates ────────────────────────────────────────────────────────────

    /** @test */
    public function rating_summaries_are_unaffected_by_display_dates(): void
    {
        $product = $this->createProduct(now()->subDays(365));
        $this->customerReview($product, User::factory()->create(), ['rating' => 5, 'verified_purchase' => true]);
        $this->approveAll($this->batch($product, 3)); // ratings 2, 3, 4

        $summary = app(ReviewManagerInterface::class)->getSummaryForSubjects('product', [$product->id]);

        $this->assertSame(['rating_sum' => 14, 'rating_count' => 4], $summary[$product->id]);
    }

    // ── Migration backfill ────────────────────────────────────────────────────

    /** @test */
    public function the_migration_backfills_display_dates_and_names_and_is_reversible(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        $migration = require base_path('Modules/Review/Infrastructure/Persistence/Migrations/2026_12_10_000001_add_published_at_to_reviews_table.php');
        $product = $this->createProduct(now()->subDays(365));
        $user = User::factory()->create();

        $migration->down();
        $this->assertFalse(Schema::hasColumn('reviews', 'published_at'));

        $realAt = now()->subHour();
        $customerId = DB::table('reviews')->insertGetId([
            'uuid' => 'bdr-CUST01', 'subject_type' => 'product', 'subject_id' => $product->id,
            'user_id' => $user->id, 'body' => 'x', 'verified_purchase' => false, 'status' => 'approved',
            'is_ai_generated' => false, 'created_at' => $realAt, 'updated_at' => $realAt,
        ]);
        $aiIds = [];
        foreach (['سارا', '', null, 'رضا'] as $i => $name) {
            $aiIds[] = DB::table('reviews')->insertGetId([
                'uuid' => "bdr-AI000{$i}", 'subject_type' => 'product', 'subject_id' => $product->id,
                'user_id' => null, 'author_name' => $name, 'rating' => 4, 'body' => 'x', 'verified_purchase' => false,
                'status' => 'approved', 'is_ai_generated' => true, 'ai_generation_id' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $migration->up();

        $customer = Review::query()->findOrFail($customerId);
        $this->assertTrue($customer->published_at->equalTo($realAt));

        $minutes = [];
        foreach (Review::query()->whereIn('id', $aiIds)->get() as $ai) {
            $this->assertTrue($ai->published_at->betweenIncluded(now()->subDays(60), now()));
            $this->assertTrue($ai->created_at->equalTo(now()), 'created_at must never change');
            $this->assertNotSame('', trim((string) $ai->author_name));
            $minutes[] = $ai->published_at->format('Y-m-d H:i');
        }
        $this->assertCount(4, array_unique($minutes));
    }
}
