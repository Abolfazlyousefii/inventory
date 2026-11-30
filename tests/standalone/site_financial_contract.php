<?php

require __DIR__.'/../../app/Support/SiteOrderFinancials.php';

use App\Support\SiteOrderFinancials;

function check(bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
}

$receipt = ['reference' => 'GATE-001', 'status' => 'success', 'amount' => 160000, 'allocated_amount' => 160000, 'paid_at' => '2026-11-30'];
$contract = ['currency' => 'IRT', 'credit_used' => 10000000, 'receipts' => [$receipt]];
$normalized = SiteOrderFinancials::normalize($contract, 101600000);
check($normalized['credit_used'] === 100000000, 'Credit must convert once.');
check($normalized['receipts'][0]['amount'] === 1600000, 'Receipt must convert once.');
$contract['currency'] = 'IRR';
check(SiteOrderFinancials::normalize($contract, 10160000)['receipts'][0]['amount'] === 160000, 'Rial must not be multiplied.');
check(SiteOrderFinancials::normalize(['currency'=>'IRR','credit_used'=>100000000,'receipts'=>[]], 100000000)['receipts'] === [], 'Credit-only is not a receipt.');
$contract = ['currency'=>'IRR','credit_used'=>0,'receipts'=>[array_replace($receipt,['amount'=>200000,'allocated_amount'=>160000])]];
check(SiteOrderFinancials::normalize($contract, 160000)['unallocated'] === 40000, 'Receipt used to settle old debt must not be counted as order allocation.');
foreach ([null, ['currency'=>'IRR','credit_used'=>0,'receipts'=>[]], ['currency'=>'IRR','credit_used'=>0,'receipts'=>[array_replace($receipt,['status'=>'pending'])]], ['currency'=>'IRR','credit_used'=>0,'receipts'=>[$receipt,$receipt]], ['currency'=>'IRR','credit_used'=>0,'receipts'=>[array_replace($receipt,['allocated_amount'=>160001])]]] as $invalid) {
    try { SiteOrderFinancials::normalize($invalid, 160000); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Invalid financial contract accepted.');
}
echo "Site financial contract: passed\n";
