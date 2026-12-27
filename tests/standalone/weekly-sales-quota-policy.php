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

foreach ([[100, 0, 30, 'normal'], [100, 0, 31, 'approval_required'], [100, 20, 10, 'normal'], [100, 20, 25, 'approval_required'], [100, 20, 30, 'approval_required'], [100, 20, 31, 'absolute_limit'], [100, 45, 5, 'approval_required'], [100, 50, 1, 'absolute_limit'], [9, 0, 2, 'normal'], [9, 0, 4, 'approval_required'], [3, 0, 1, 'approval_required'], [1, 0, 1, 'absolute_limit']] as [$base, $used, $quantity, $expected]) {
    $result = WeeklySalesQuotaPeriod::evaluate($base, $used, $quantity, 1000);
    $assert($expected, $result['result']);
}
$assert(100, WeeklySalesQuotaPeriod::evaluate(1000, 200, 100, 800)['normal_remaining']);
$assert(10, WeeklySalesQuotaPeriod::evaluate(100, 0, 10, 10)['normal_available']);
$assert('stock', WeeklySalesQuotaPeriod::evaluate(100, 0, 31, 30)['result']);
$assert(0, WeeklySalesQuotaPeriod::evaluate(3, 0, 1, 3)['normal_cap']);
$assert(4, WeeklySalesQuotaPeriod::evaluate(9, 0, 4, 9)['absolute_cap']);
$assert(2, WeeklySalesQuotaPeriod::evaluate(9, 0, 2, 9)['normal_cap']);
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
