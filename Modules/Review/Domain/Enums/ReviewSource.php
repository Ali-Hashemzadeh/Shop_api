<?php

declare(strict_types=1);

namespace Modules\Review\Domain\Enums;

/**
 * Where a review came from. Derived from the stored `is_ai_generated` flag —
 * not a column of its own — and exposed so the storefront can badge AI reviews.
 */
enum ReviewSource: string
{
    case Customer = 'customer';
    case Ai = 'ai';

    public static function fromFlag(bool $isAiGenerated): self
    {
        return $isAiGenerated ? self::Ai : self::Customer;
    }
}
