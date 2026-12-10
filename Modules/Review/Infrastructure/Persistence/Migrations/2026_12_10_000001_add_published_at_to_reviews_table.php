<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Catalog\Domain\Contracts\CatalogManagerInterface;

/**
 * Display date for reviews (`published_at`), separate from the audit `created_at`.
 *
 * Public review endpoints sort and show by `published_at`. Customer reviews use
 * their real creation time; AI-generated reviews (published in batches, so their
 * `created_at` values cluster within seconds) get a random date spread over the
 * configured window. `created_at` is never changed.
 *
 * Backfill (up):
 *   - customer reviews: published_at = created_at;
 *   - AI reviews: a random date in [now − window, now], never before the product
 *     was created, no two AI reviews of one product on the same minute;
 *   - AI reviews with a blank author_name: the configured fallback name.
 *
 * The backfill is self-contained on purpose (no application classes beyond the
 * published Catalog contract) so later refactors cannot break this migration.
 *
 * down() drops the index and the column; names backfilled by up() are kept
 * (they replace blanks only and cannot be told apart afterwards).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->timestamp('published_at')->nullable()->after('status');
            $table->index(['subject_type', 'subject_id', 'status', 'published_at']);
        });

        DB::table('reviews')
            ->where('is_ai_generated', false)
            ->update(['published_at' => DB::raw('created_at')]);

        $fallback = (string) config('review.fallback_author_name', 'کاربر فروشگاه');
        DB::table('reviews')
            ->where('is_ai_generated', true)
            ->where(fn ($q) => $q->whereNull('author_name')->orWhere('author_name', ''))
            ->update(['author_name' => $fallback]);

        $this->backfillAiDisplayDates();
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex(['subject_type', 'subject_id', 'status', 'published_at']);
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropColumn('published_at');
        });
    }

    private function backfillAiDisplayDates(): void
    {
        $aiRows = DB::table('reviews')
            ->where('is_ai_generated', true)
            ->orderBy('id')
            ->get(['id', 'subject_type', 'subject_id']);

        if ($aiRows->isEmpty()) {
            return;
        }

        $now = Carbon::now();
        $windowDays = max((int) config('review.ai_display_date_window_days', 60), 0);
        $productCreatedAt = $this->productCreationDates(
            $aiRows->where('subject_type', 'product')->pluck('subject_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
        );

        foreach ($aiRows->groupBy(fn ($row) => $row->subject_type.':'.$row->subject_id) as $rows) {
            $first = $rows->first();
            $from = $now->copy()->subDays($windowDays);
            $createdAt = $first->subject_type === 'product' ? ($productCreatedAt[(int) $first->subject_id] ?? null) : null;

            if ($createdAt !== null && $createdAt->greaterThan($from)) {
                $from = $createdAt->copy();
            }
            if ($from->greaterThan($now)) {
                $from = $now->copy();
            }

            $taken = [];
            foreach ($rows as $row) {
                $ts = $this->freeTimestamp($from->getTimestamp(), $now->getTimestamp(), $taken);
                $taken[intdiv($ts, 60)] = true;

                DB::table('reviews')->where('id', $row->id)->update([
                    'published_at' => Carbon::createFromTimestamp($ts, $now->getTimezone()),
                ]);
            }
        }
    }

    /** Random second in [from, to] on an untaken minute (any second if none is free). */
    private function freeTimestamp(int $from, int $to, array $taken): int
    {
        for ($i = 0; $i < 25; $i++) {
            $ts = random_int($from, $to);
            if (! isset($taken[intdiv($ts, 60)])) {
                return $ts;
            }
        }

        for ($minute = intdiv($from, 60), $last = intdiv($to, 60); $minute <= $last; $minute++) {
            if (! isset($taken[$minute])) {
                return random_int(max($minute * 60, $from), min($minute * 60 + 59, $to));
            }
        }

        return random_int($from, $to);
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, Carbon>
     */
    private function productCreationDates(array $productIds): array
    {
        if ($productIds === [] || ! app()->bound(CatalogManagerInterface::class)) {
            return [];
        }

        $dates = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            foreach (app(CatalogManagerInterface::class)->getProductReferencesByIds($chunk) as $id => $ref) {
                if ($ref->createdAt !== null) {
                    $dates[(int) $id] = Carbon::instance($ref->createdAt);
                }
            }
        }

        return $dates;
    }
};
