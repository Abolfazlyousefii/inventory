<?php
require __DIR__.'/../../app/Services/CnyPriceCalculator.php';
use App\Services\CnyPriceCalculator;
$c = new CnyPriceCalculator();
function same($actual, $expected): void { if ($actual !== $expected) throw new RuntimeException(var_export([$actual, $expected], true)); }
$f = ['buffer_bp'=>400, 'rounding_step_rial'=>10000, 'rounding_mode'=>'ceil'];
same($c->calculate('5', 400000, '30', $f)['sell_rial'], 2980000);
same($c->calculate('5', 400000, '20')['sell_rial'], 2550000);
foreach (['ceil'=>2920000,'nearest'=>2910000,'floor'=>2910000] as $mode=>$expected) {
    $settings = ['buffer_bp'=>200,'rounding_step_rial'=>10000,'rounding_mode'=>$mode];
    $quote = $c->calculate('5',400000,'30',$settings);
    same($quote['sell_rial'],$expected);
    same($c->marginFromPolicy($quote['policy']),'30');
    same($c->formulaFromPolicy($quote['policy']),$settings);
}
same($c->calculate('1',10500,'50',['buffer_bp'=>0,'rounding_step_rial'=>2000,'rounding_mode'=>'nearest'])['sell_rial'],22000);
same($c->calculate('100000',100000000,'99',['buffer_bp'=>10000,'rounding_step_rial'=>1000000000,'rounding_mode'=>'ceil'])['sell_rial'],2000000000000000);
same($c->marginFromPolicy('unrecognized'),null);
echo "Dynamic PHP pricing checks passed\n";
