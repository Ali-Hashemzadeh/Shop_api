<?php

namespace Tests\Unit\Review;

use Carbon\Carbon;
use Modules\Review\Application\Support\AiDisplayDatePicker;
use PHPUnit\Framework\TestCase;

class AiDisplayDatePickerTest extends TestCase
{
    private function now(): Carbon
    {
        return Carbon::parse('2026-12-10 12:00:00', 'UTC');
    }

    /** @test */
    public function picks_are_inside_the_window_and_never_in_the_future(): void
    {
        $picker = new AiDisplayDatePicker;

        for ($i = 0; $i < 200; $i++) {
            $at = $picker->pick($this->now(), 60);
            $this->assertTrue($at->betweenIncluded($this->now()->subDays(60), $this->now()));
        }
    }

    /** @test */
    public function the_range_starts_at_the_product_creation_when_it_is_younger_than_the_window(): void
    {
        $picker = new AiDisplayDatePicker;
        $created = $this->now()->subDays(5);

        $this->assertTrue($picker->rangeStart($this->now(), 60, $created)->equalTo($created));
        $this->assertTrue($picker->rangeStart($this->now(), 60, $this->now()->subDays(100))->equalTo($this->now()->subDays(60)));
        // A creation time in the future clamps to now.
        $this->assertTrue($picker->rangeStart($this->now(), 60, $this->now()->addDay())->equalTo($this->now()));
    }

    /** @test */
    public function taken_minutes_are_avoided_even_when_almost_all_are_taken(): void
    {
        $picker = new AiDisplayDatePicker;
        $now = $this->now();
        $from = $now->copy()->subMinutes(10);

        // Window of ~10 minutes with every minute but one taken.
        $taken = [];
        for ($m = AiDisplayDatePicker::minuteKey($from); $m <= AiDisplayDatePicker::minuteKey($now); $m++) {
            $taken[$m] = true;
        }
        $free = AiDisplayDatePicker::minuteKey($now) - 4;
        unset($taken[$free]);

        $at = $picker->pick($now, 60, $from, $taken);

        $this->assertSame($free, AiDisplayDatePicker::minuteKey($at));
    }

    /** @test */
    public function a_range_with_no_free_minute_still_returns_a_date_in_range(): void
    {
        $picker = new AiDisplayDatePicker;
        $now = $this->now();
        $from = $now->copy()->subSeconds(20);
        $taken = [AiDisplayDatePicker::minuteKey($from) => true, AiDisplayDatePicker::minuteKey($now) => true];

        $at = $picker->pick($now, 60, $from, $taken);

        $this->assertTrue($at->betweenIncluded($from, $now));
    }

    /** @test */
    public function a_zero_day_window_returns_now(): void
    {
        $this->assertTrue((new AiDisplayDatePicker)->pick($this->now(), 0)->equalTo($this->now()));
    }
}
