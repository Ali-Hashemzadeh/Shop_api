<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | AI review display date
    |--------------------------------------------------------------------------
    | When an approved AI draft is published as a review, it gets a random
    | display date (`reviews.published_at`) between now and this many days ago.
    | The date is never in the future, never before the product was created, and
    | no two AI reviews of one product share a minute. The real `created_at` is
    | kept for auditing and is shown only on admin endpoints.
    */
    'ai_display_date_window_days' => (int) env('REVIEW_AI_DISPLAY_WINDOW_DAYS', 60),

    /*
    |--------------------------------------------------------------------------
    | Fallback author name
    |--------------------------------------------------------------------------
    | Public responses always carry a non-empty `author_name`. Used for a
    | customer with no name on file, or an AI review with a blank persona.
    */
    'fallback_author_name' => env('REVIEW_FALLBACK_AUTHOR_NAME', 'کاربر فروشگاه'),
];
