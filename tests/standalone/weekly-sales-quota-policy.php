<?php

require_once __DIR__.'/../../app/Services/WeeklySalesQuotaPeriod.php';

use App\Services\WeeklySalesQuotaPeriod;

$assertions = 0;
$assert = static function ($expected, $actual) use (&$assertions): void {
    ++$assertions;
    if ($expected !== $actual) {
        throw new RuntimeException('Expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
};

// With 100 sellable units, thresholds are inclusive at 30 and 50, with real stock always enforced.
foreach ([30 => 'normal', 31 => 'approval_required', 50 => 'approval_required',
    51 => 'absolute_limit', 100 => 'absolute_limit', 101 => 'stock'] as $quantity => $expected) {
    $assert($expected, WeeklySalesQuotaPeriod::evaluate(100, 0, $quantity, 100)['result']);
}
foreach ([[100, 0, 30, 'normal'], [100, 0, 31, 'approval_required'], [100, 20, 10, 'normal'], [100, 20, 25, 'approval_required'], [100, 20, 30, 'approval_required'], [100, 20, 31, 'absolute_limit'], [100, 45, 5, 'approval_required'], [100, 50, 1, 'absolute_limit'], [9, 0, 2, 'normal'], [9, 0, 4, 'approval_required'], [3, 0, 1, 'approval_required'], [1, 0, 1, 'absolute_limit']] as [$base, $used, $quantity, $expected]) {
    $result = WeeklySalesQuotaPeriod::evaluate($base, $used, $quantity, 1000);
    $assert($expected, $result['result']);
}
$assert(100, WeeklySalesQuotaPeriod::evaluate(1000, 200, 100, 800)['normal_remaining']);
$assert(10, WeeklySalesQuotaPeriod::evaluate(100, 0, 10, 10)['normal_available']);
$assert('stock', WeeklySalesQuotaPeriod::evaluate(100, 0, 31, 30)['result']);
foreach ([1, 2, 3, 4] as $available) {
    foreach ([[$available, 0], [100, 50], [100, 60]] as [$base, $used]) {
        $low = WeeklySalesQuotaPeriod::evaluate($base, $used, $available, $available);
        $assert(true, $low['low_stock_exempt']);
        $assert('normal', $low['result']);
        $assert($available, $low['normal_available']);
        $assert($available, $low['absolute_available']);
        $assert(0, $low['excess']);
        $assert($used + $available, $low['projected_usage']);
        $assert('stock', WeeklySalesQuotaPeriod::evaluate($base, $used, $available + 1, $available)['result']);
    }
}
$assert('stock', WeeklySalesQuotaPeriod::evaluate(0, 0, 1, 0)['result']);
$assert(false, WeeklySalesQuotaPeriod::lowStockExempt(0));
foreach (range(5, 9) as $available) {
    foreach ([3 => 'normal', 4 => 'approval_required', 5 => 'approval_required', 6 => $available < 6 ? 'stock' : 'absolute_limit'] as $quantity => $expected) {
        $result = WeeklySalesQuotaPeriod::evaluate(10, 0, $quantity, $available);
        $assert(false, $result['low_stock_exempt']);
        $assert($expected, $result['result']);
    }
}
foreach ([3 => 'normal', 4 => 'approval_required', 5 => 'approval_required', 6 => 'absolute_limit', 10 => 'absolute_limit'] as $quantity => $expected) {
    $result = WeeklySalesQuotaPeriod::evaluate(10, 0, $quantity, 10);
    $assert(false, $result['low_stock_exempt']);
    $assert($expected, $result['result']);
}
// A replenishment ends the exemption without resetting the original weekly basis or usage.
$assert('absolute_limit', WeeklySalesQuotaPeriod::evaluate(100, 50, 1, 5)['result']);
$assert('approval_required', WeeklySalesQuotaPeriod::evaluate(9, 0, 3, 5)['result']);
$boundary98 = WeeklySalesQuotaPeriod::evaluate(196, 0, 98, 196);
$assert(58, $boundary98['normal_cap']);
$assert(98, $boundary98['absolute_cap']);
$assert('approval_required', $boundary98['result']);
$assert('absolute_limit', WeeklySalesQuotaPeriod::evaluate(196, 0, 99, 196)['result']);
// A new week can have a smaller fixed basis even on the same saved preinvoice.
foreach ([29 => 'normal', 30 => 'approval_required', 49 => 'approval_required', 50 => 'absolute_limit', 98 => 'absolute_limit'] as $quantity => $expected) {
    $assert($expected, WeeklySalesQuotaPeriod::evaluate(98, 0, $quantity, 98)['result']);
}
$assert('absolute_limit', WeeklySalesQuotaPeriod::evaluate(98, 1, 49, 98)['result']);
foreach ([-1, 0] as $qty) {
    try { WeeklySalesQuotaPeriod::evaluate(100, 0, $qty, 100); } catch (InvalidArgumentException $e) { ++$assertions; continue; }
    throw new RuntimeException('Invalid quantity accepted');
}
echo "Weekly quota policy: $assertions assertions passed.\n";
