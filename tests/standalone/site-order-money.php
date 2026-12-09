<?php
require __DIR__.'/../../app/Support/SiteOrderFinancials.php';
use App\Support\SiteOrderFinancials as Money;
foreach ([[160000, 'IRT', 1600000], [160000, 'IRR', 160000], ['10206000', 'toman', 102060000], [0, 'rial', 0]] as [$input,$unit,$expected]) {
    if (Money::rial($input, Money::factor($unit)) !== $expected) throw new RuntimeException('Unexpected conversion');
}
foreach ([-1, 1.5, '1.5', null, PHP_INT_MAX] as $input) {
    try { Money::rial($input, 10); } catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Invalid amount accepted');
}
try { Money::factor('USD'); throw new RuntimeException('Invalid unit accepted'); } catch (InvalidArgumentException $e) {}
echo "Site order money checks passed\n";
