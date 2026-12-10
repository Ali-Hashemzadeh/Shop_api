<?php

declare(strict_types=1);

namespace Modules\Review\Application\Actions;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Modules\Catalog\Domain\Contracts\CatalogManagerInterface;
use Modules\Review\Application\Support\AiDisplayDatePicker;
use Modules\Review\Domain\Enums\ReviewStatus;
use Modules\Review\Domain\Enums\ReviewSubjectType;
use Modules\Review\Domain\Models\Review;

/**
 * Publishes an approved AI draft as an already-moderated review.
 *
 * Unlike CreateOrUpdateReviewAction (the authored-review upsert), this creates a
 * fresh row with no owning user every time — AI reviews are not keyed on a user,
 * so the composite unique index never applies to them (its NULL user_id is
 * distinct). The row is born `approved` because an admin already reviewed and
 * signed off on the draft; provenance is stamped for audit.
 *
 * The row's real `created_at` stays the moment of approval (audit). Its display
 * date `published_at` is spread out by AiDisplayDatePicker: random within the
 * configured window, never before the product existed, and on a minute no other
 * AI review of the same subject uses. The subject's AI rows are locked first so
 * two concurrent approvals cannot pick the same minute.
 */
class PublishAiReviewAction
{
    public function __construct(
        private readonly CatalogManagerInterface $catalog,
        private readonly AiDisplayDatePicker $picker,
    ) {}

    public function handle(
        ReviewSubjectType $subjectType,
        int $subjectId,
        string $authorName,
        int $rating,
        ?string $title,
        string $body,
        int $aiGenerationId,
    ): Review {
        $notBefore = $this->subjectCreatedAt($subjectType, $subjectId);

        return DB::transaction(function () use ($subjectType, $subjectId, $authorName, $rating, $title, $body, $aiGenerationId, $notBefore): Review {
            $takenMinutes = Review::query()
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->where('is_ai_generated', true)
                ->whereNotNull('published_at')
                ->lockForUpdate()
                ->pluck('published_at')
                ->mapWithKeys(fn ($at): array => [AiDisplayDatePicker::minuteKey(Carbon::parse($at)) => true])
                ->all();

            $publishedAt = $this->picker->pick(
                now(),
                (int) config('review.ai_display_date_window_days', 60),
                $notBefore,
                $takenMinutes,
            );

            /** @var Review $review */
            $review = Review::query()->create([
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'user_id' => null,
                'author_name' => $authorName,
                'rating' => $rating,
                'title' => $title,
                'body' => $body,
                'gallery_media_ids' => null,
                'verified_purchase' => false,
                'status' => ReviewStatus::Approved->value,
                'is_ai_generated' => true,
                'ai_generation_id' => $aiGenerationId,
                'published_at' => $publishedAt,
            ]);

            return $review;
        });
    }

    /** Product creation time via the Catalog contract (null when unknown). */
    private function subjectCreatedAt(ReviewSubjectType $subjectType, int $subjectId): ?CarbonInterface
    {
        if ($subjectType !== ReviewSubjectType::Product) {
            return null;
        }

        return ($this->catalog->getProductReferencesByIds([$subjectId])[$subjectId] ?? null)?->createdAt;
    }
}
