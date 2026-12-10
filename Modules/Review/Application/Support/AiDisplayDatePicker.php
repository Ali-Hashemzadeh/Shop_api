<?php

declare(strict_types=1);

namespace Modules\Review\Application\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Picks the display date (`published_at`) of an AI-generated review.
 *
 * An admin publishes a whole AI batch at once, so the real `created_at` values
 * cluster within seconds. The storefront shows this spread-out date instead:
 *
 *   - uniformly random within [now − window, now], never in the future;
 *   - never before `$notBefore` (the product's creation time) when given;
 *   - never on a minute already taken by another AI review of the same subject
 *     (`$takenMinutes`), so dates also differ within one batch.
 *
 * When the allowed range is too short to hold a free minute (e.g. a product
 * created moments ago), a random second in the range is returned instead —
 * a date in range always wins over minute uniqueness.
 *
 * Pure: no queries. The caller supplies the taken minutes (from its own table).
 */
class AiDisplayDatePicker
{
    private const RANDOM_ATTEMPTS = 25;

    /** Minute bucket of a timestamp — the unit of the "no two on one minute" rule. */
    public static function minuteKey(CarbonInterface $at): int
    {
        return intdiv($at->getTimestamp(), 60);
    }

    /**
     * The earliest allowed display date: the window start, moved later if the
     * product is younger than the window, and never later than now.
     */
    public function rangeStart(CarbonInterface $now, int $windowDays, ?CarbonInterface $notBefore = null): Carbon
    {
        $start = Carbon::instance($now)->subDays(max($windowDays, 0));

        if ($notBefore !== null && $notBefore->greaterThan($start)) {
            $start = Carbon::instance($notBefore);
        }

        return $start->greaterThan($now) ? Carbon::instance($now) : $start;
    }

    /**
     * @param  array<int, true>  $takenMinutes  minute keys (see minuteKey()) already used
     */
    public function pick(CarbonInterface $now, int $windowDays, ?CarbonInterface $notBefore = null, array $takenMinutes = []): Carbon
    {
        $from = $this->rangeStart($now, $windowDays, $notBefore)->getTimestamp();
        $to = $now->getTimestamp();

        // Fast path: the range is large (60 days = 86,400 minutes), so a random
        // draw almost never collides.
        for ($i = 0; $i < self::RANDOM_ATTEMPTS; $i++) {
            $ts = random_int($from, $to);

            if (! isset($takenMinutes[intdiv($ts, 60)])) {
                return $this->at($ts, $now);
            }
        }

        // Slow path: list every free minute in range and draw one of those.
        $free = [];
        for ($minute = intdiv($from, 60), $last = intdiv($to, 60); $minute <= $last; $minute++) {
            if (! isset($takenMinutes[$minute])) {
                $free[] = $minute;
            }
        }

        if ($free === []) {
            return $this->at(random_int($from, $to), $now);
        }

        $minute = $free[random_int(0, count($free) - 1)];
        $ts = random_int(max($minute * 60, $from), min($minute * 60 + 59, $to));

        return $this->at($ts, $now);
    }

    private function at(int $timestamp, CarbonInterface $now): Carbon
    {
        return Carbon::createFromTimestamp($timestamp, $now->getTimezone());
    }
}
