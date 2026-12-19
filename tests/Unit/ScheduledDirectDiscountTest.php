<?php
namespace Tests\Unit;

use App\Services\Sales\ScheduledDirectDiscount;
use PHPUnit\Framework\TestCase;

final class ScheduledDirectDiscountTest extends TestCase
{
    public function test_window_is_inclusive_at_start_exclusive_at_end(): void
    {
        $s = '2026-12-19 10:00:00'; $e = '2026-12-20 23:59:00';
        self::assertFalse(ScheduledDirectDiscount::activeAt($s, $e, '2026-12-19 09:59:59'));
        self::assertTrue(ScheduledDirectDiscount::activeAt($s, $e, $s));
        self::assertTrue(ScheduledDirectDiscount::activeAt($s, $e, '2026-12-20 23:58:59'));
        self::assertFalse(ScheduledDirectDiscount::activeAt($s, $e, $e));
        self::assertFalse(ScheduledDirectDiscount::activeAt(null, $e, $s));
    }

    public function test_three_modes_and_repricing(): void
    {
        $round = static fn ($raw) => $raw / 10;
        foreach (['percent'=>10,'fixed_amount'=>21000,'fixed_final'=>189000] as $mode=>$value) {
            self::assertSame(189000.0, ScheduledDirectDiscount::quote(2100000, 210000.0, $mode, $value, $round));
        }
        self::assertSame(225000.0, ScheduledDirectDiscount::quote(2500000,250000.0,'percent',10,$round));
        self::assertSame(229000.0, ScheduledDirectDiscount::quote(2500000,250000.0,'fixed_amount',21000,$round));
        self::assertSame(189000.0, ScheduledDirectDiscount::quote(2500000,250000.0,'fixed_final',189000,$round));
        self::assertNull(ScheduledDirectDiscount::quote(1800000,180000.0,'fixed_final',189000,$round));
        self::assertNull(ScheduledDirectDiscount::quote(100000,10000.0,'fixed_amount',21000,$round));
        self::assertNull(ScheduledDirectDiscount::quote(2100000,210000.0,'percent',0,$round));
    }

    public function test_rounding_cannot_create_a_free_or_non_discounted_product(): void
    {
        $round = static fn ($raw) => floor($raw / 10000) * 1000;
        self::assertNull(ScheduledDirectDiscount::quote(10000,1000.0,'percent',99,$round));
        $roundUp = static fn ($raw) => ceil($raw / 10000) * 1000;
        self::assertNull(ScheduledDirectDiscount::quote(10000,1000.0,'percent',1,$roundUp));
    }
}
