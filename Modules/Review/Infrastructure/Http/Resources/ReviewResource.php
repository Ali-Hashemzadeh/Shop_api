<?php

declare(strict_types=1);

namespace Modules\Review\Infrastructure\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Review\Domain\DTOs\ReviewDTO;

/**
 * Customer-facing shape of a review. Accepts the DTO only, never the model.
 *
 * - `author_name` is never empty: the AI persona, the customer's full name, or
 *   the configured fallback. No user id or contact detail is exposed.
 * - `source` (`ai` | `customer`) and `is_ai_generated` let the storefront badge
 *   AI-generated reviews.
 * - `created_at` and `published_at` both carry the DISPLAY date. For an AI
 *   review that is the spread-out date, not the real insert time, so a batch
 *   never shows as created at one moment. The real `created_at` is admin-only
 *   (see AdminReviewResource).
 *
 * @mixin ReviewDTO
 */
class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ReviewDTO $dto */
        $dto = $this->resource;

        $displayDate = $dto->displayDate()->toISOString();

        return [
            'id' => $dto->uuid,
            'subject_type' => $dto->subjectType,
            'subject_id' => $dto->subjectId,
            'author_name' => $dto->displayName,
            'source' => $dto->source(),
            'is_ai_generated' => $dto->isAiGenerated,
            'rating' => $dto->rating,
            'title' => $dto->title,
            'body' => $dto->body,
            'gallery_urls' => $dto->galleryUrls,
            'verified_purchase' => $dto->verifiedPurchase,
            'status' => $dto->status,
            'seller_reply' => $dto->sellerReply,
            'seller_reply_at' => $dto->sellerReplyAt?->toISOString(),
            'published_at' => $displayDate,
            'created_at' => $displayDate,
        ];
    }
}
