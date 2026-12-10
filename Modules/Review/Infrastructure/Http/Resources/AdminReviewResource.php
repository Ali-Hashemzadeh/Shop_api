<?php

declare(strict_types=1);

namespace Modules\Review\Infrastructure\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Review\Domain\DTOs\ReviewDTO;

/**
 * Admin shape of a review: everything the public shape has, plus the audit
 * data — the REAL `created_at` (insert time), the display date `published_at`
 * kept separate, the owning `user_id` (null for AI reviews), and
 * `ai_generation_id` (loose ref into ProductReviewAI).
 *
 * @mixin ReviewDTO
 */
class AdminReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ReviewDTO $dto */
        $dto = $this->resource;

        return [
            'id' => $dto->uuid,
            'subject_type' => $dto->subjectType,
            'subject_id' => $dto->subjectId,
            'user_id' => $dto->userId,
            'author_name' => $dto->displayName,
            'source' => $dto->source(),
            'is_ai_generated' => $dto->isAiGenerated,
            'ai_generation_id' => $dto->aiGenerationId,
            'rating' => $dto->rating,
            'title' => $dto->title,
            'body' => $dto->body,
            'gallery_urls' => $dto->galleryUrls,
            'verified_purchase' => $dto->verifiedPurchase,
            'status' => $dto->status,
            'seller_reply' => $dto->sellerReply,
            'seller_reply_at' => $dto->sellerReplyAt?->toISOString(),
            'published_at' => $dto->displayDate()->toISOString(),
            'created_at' => $dto->createdAt->toISOString(),
        ];
    }
}
