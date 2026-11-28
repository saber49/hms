<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\IncomingOrderController;
use PHPUnit\Framework\TestCase;

class IncomingOrderDateWindowTest extends TestCase
{
    public function test_new_day_in_next_month_is_allowed_but_outliers_are_rejected(): void
    {
        $controller = new IncomingOrderController();
        $monthError = new \ReflectionMethod($controller, 'monthError');
        $days = fn (string $date) => [['datum' => $date]];

        $this->assertNull($monthError->invoke($controller, $days('2026-12-01'), 11, 2026, []));
        $this->assertNull($monthError->invoke($controller, $days('2026-11-01'), 11, 2026, []));
        $this->assertNotNull($monthError->invoke($controller, $days('2026-10-31'), 11, 2026, []));
        $this->assertNotNull($monthError->invoke($controller, $days('2026-13-01'), 11, 2026, []));
        $this->assertNotNull($monthError->invoke($controller, $days('2027-11-02'), 11, 2026, []));
        $this->assertNull($monthError->invoke($controller, $days('2026-10-31'), 11, 2026, ['2026-10-31']));
    }
}
