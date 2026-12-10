<?php

declare(strict_types=1);

namespace Modules\Review\Domain\DTOs;

use Carbon\Carbon;
use Modules\Review\Domain\Enums\ReviewSource;
use Modules\Review\Domain\Enums\ReviewStatus;
use Modules\Review\Domain\Enums\ReviewSubjectType;
use Modules\Review\Domain\Models\Review;

/**
 * Immutable view of one review crossing the module boundary.
 *
 * `galleryUrls` are resolved public URLs (batch-hydrated through
 * MediaManagerInterface by the manager) — raw media ids never cross the wall.
 *
 * Two dates: `createdAt` is the real insert time (audit — admin surfaces only);
 * `publishedAt` is the display date public surfaces sort and show by (equal to
 * `createdAt` for customer reviews, spread out for AI reviews).
 */
class ReviewDTO
{
    /**
     * @param  list<string>  $galleryUrls
     */
    public function __construct(
        public readonly int $id,
        public readonly string $uuid,
        public readonly string $subjectType,
        public readonly int $subjectId,
        public readonly ?int $userId,
        public readonly ?int $rating,
        public readonly string $body,
        public readonly array $galleryUrls,
        public readonly bool $verifiedPurchase,
        public readonly string $status,
        public readonly ?string $sellerReply,
        public readonly ?Carbon $sellerReplyAt,
        public readonly Carbon $createdAt,
        // Stored AI persona (null for customer reviews). See `displayName` for
        // the name to render.
        public readonly ?string $authorName = null,
        // Short headline, used only by AI reviews today.
        public readonly ?string $title = null,
        public readonly bool $isAiGenerated = false,
        // Always non-empty: AI persona, or the customer's full name, or the
        // configured fallback. Resolved by the manager.
        public readonly string $displayName = '',
        public readonly ?Carbon $publishedAt = null,
        public readonly ?int $aiGenerationId = null,
    ) {}

    /** `ai` | `customer` (see ReviewSource). */
    public function source(): string
    {
        return ReviewSource::fromFlag($this->isAiGenerated)->value;
    }

    /** The date public surfaces show; falls back to `createdAt` for safety. */
    public function displayDate(): Carbon
    {
        return $this->publishedAt ?? $this->createdAt;
    }

    /**
     * @param  list<string>  $galleryUrls
     */
    public static function fromModel(Review $review, array $galleryUrls = [], string $displayName = ''): self
    {
        return new self(
            id: $review->id,
            uuid: (string) $review->uuid,
            subjectType: $review->subject_type instanceof ReviewSubjectType
                ? $review->subject_type->value
                : (string) $review->subject_type,
            subjectId: (int) $review->subject_id,
            userId: $review->user_id !== null ? (int) $review->user_id : null,
            rating: $review->rating,
            body: (string) $review->body,
            galleryUrls: $galleryUrls,
            verifiedPurchase: (bool) $review->verified_purchase,
            status: $review->status instanceof ReviewStatus
                ? $review->status->value
                : (string) $review->status,
            sellerReply: $review->seller_reply,
            sellerReplyAt: $review->seller_reply_at !== null
                ? Carbon::parse($review->seller_reply_at)
                : null,
            createdAt: Carbon::parse($review->created_at),
            authorName: $review->author_name,
            title: $review->title,
            isAiGenerated: (bool) $review->is_ai_generated,
            displayName: $displayName,
            publishedAt: $review->published_at !== null ? Carbon::parse($review->published_at) : null,
            aiGenerationId: $review->ai_generation_id !== null ? (int) $review->ai_generation_id : null,
        );
    }
}
