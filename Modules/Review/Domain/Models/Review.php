<?php

namespace Modules\Review\Domain\Models;

use App\Support\HasPublicCode;
use App\Support\PublicCodeEntity;
use Illuminate\Database\Eloquent\Model;
use Modules\Review\Domain\Enums\ReviewStatus;
use Modules\Review\Domain\Enums\ReviewSubjectType;

class Review extends Model
{
    use HasPublicCode;

    protected $fillable = [
        'subject_type',
        'subject_id',
        'user_id',
        'author_name',
        'rating',
        'title',
        'body',
        'gallery_media_ids',
        'verified_purchase',
        'status',
        'is_ai_generated',
        'ai_generation_id',
        'seller_reply',
        'seller_reply_at',
        'published_at',
    ];

    protected $casts = [
        // Enum-backed whitelist — never free text.
        'subject_type' => ReviewSubjectType::class,
        'status' => ReviewStatus::class,
        'rating' => 'integer',
        'gallery_media_ids' => 'array',
        'verified_purchase' => 'boolean',
        'is_ai_generated' => 'boolean',
        'ai_generation_id' => 'integer',
        'seller_reply_at' => 'datetime',
        'published_at' => 'datetime',
    ];

    /**
     * `published_at` is the display date public endpoints sort and show by.
     * A customer review's display date is its real creation time, so it is
     * stamped here (once, on insert) with the exact same value as `created_at`.
     * PublishAiReviewAction sets its own spread-out date before insert, which
     * this hook leaves untouched. Edits never change it.
     */
    protected static function booted(): void
    {
        static::creating(function (Review $review): void {
            if ($review->published_at !== null) {
                return;
            }

            $now = $review->freshTimestamp();

            if ($review->created_at === null) {
                $review->created_at = $now;
            }

            $review->published_at = $review->created_at;
        });
    }

    /**
     * The customer-facing handle (`bdr-XXXXXX`) for display and support.
     * The integer id stays the structural key for the unique
     * (user_id, subject_type, subject_id) constraint and every query.
     */
    public static function publicCodeEntity(): PublicCodeEntity
    {
        return PublicCodeEntity::Review;
    }

    public static function publicCodeColumn(): string
    {
        return 'uuid';
    }
}
