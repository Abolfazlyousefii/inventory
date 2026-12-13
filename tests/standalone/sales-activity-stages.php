<?php
// No dependencies: run with php tests/standalone/sales-activity-stages.php
require __DIR__.'/../../app/Services/SalesActivity/Stages.php';
use App\Services\SalesActivity\Stages;
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$expected = [
    ['preinvoice','draft','draft',false],
    ['preinvoice','returned_to_warehouse','pre_warehouse',true],
    ['preinvoice','pending_finance','pre_finance',true],
    ['preinvoice','converted_to_invoice','converted',false],
    ['preinvoice','returned_to_sales','returned',false],
    ['preinvoice','reservation_expired','cancelled',false],
    ['invoice','pending_finance_reapproval','invoice_finance',true],
    ['invoice','ready_to_ship','ready',true],
    ['invoice','shipped','shipped',true],
    ['invoice','not_shipped','cancelled',false],
    ['invoice','returned_to_sales_after_collection','returned',false],
    ['invoice','unknown_legacy','unknown',false],
];
foreach ($expected as [$type,$status,$key,$valid]) {
    check(Stages::bucket($type,$status)===$key, "Wrong stage: $type/$status");
    check(Stages::valid($key)===$valid, "Wrong order eligibility: $type/$status");
}
// Check all declared real status constants are classified (not guessed).
foreach (['preinvoice'=>'PreinvoiceOrder','invoice'=>'Invoice'] as $type=>$model) {
    preg_match_all("/public const STATUS_[A-Z_]+ = '([^']+)'/",file_get_contents(__DIR__."/../../app/Models/$model.php"),$matches);
    check(count($matches[1])>5,'Status constants not found');
    foreach ($matches[1] as $status) check(Stages::bucket($type,$status)!=='unknown',"Unmapped: $type/$status");
}
foreach (Stages::definitions() as $key=>$def) check(isset($def['label'],$def['color'],$def['description'],$def['valid']),"Incomplete definition: $key");
echo "Sales document stage contract tests passed\n";
