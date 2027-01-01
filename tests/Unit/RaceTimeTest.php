<?php

namespace Tests\Unit;

use App\Services\RaceTime;
use PHPUnit\Framework\TestCase;

/** Dieselben Fälle wie `raceTime()` in `scripts/check-format.mjs`. */
class RaceTimeTest extends TestCase
{
    public function test_typed_times_mean_what_a_person_means(): void
    {
        foreach ([
            ['10km', '55', '55:00'], ['10km', ' 55 ', '55:00'], ['5km', '25', '25:00'], ['5km', '9', '9:00'],
            ['half_marathon', '105', '1:45:00'], ['half_marathon', '1:45', '1:45:00'], ['half_marathon', '1:45:00', '1:45:00'],
            ['marathon', '4', '4:00:00'], ['marathon', '240', '4:00:00'], ['marathon', '3.45', '3:45:00'],
            ['10km', '5545', '55:45'], ['half_marathon', '14500', '1:45:00'], ['5km', '24.30', '24:30'], ['5km', '24,30', '24:30'],
            ['10km', '52:00', '52:00'], ['10km', '0:52:00', '52:00'], ['5km', '1:45', '1:45'],
        ] as [$distance, $typed, $meant]) {
            $this->assertSame($meant, RaceTime::normalize($typed, $distance), "{$typed} über {$distance}");
            // Was herauskommt, liest sich wieder genauso.
            $this->assertSame($meant, RaceTime::normalize($meant, $distance), "{$meant} über {$distance} zweimal");
        }
    }

    public function test_what_is_no_time_stays_no_time(): void
    {
        foreach (['', 'schnell', '55:75', '1:75:00', '0', '1:2:3:4', ':', '1234567'] as $bad) {
            $this->assertNull(RaceTime::normalize($bad, '10km'), $bad);
        }
    }
}
