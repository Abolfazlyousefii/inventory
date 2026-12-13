<?php

namespace App\Services\SalesActivity;

/** Groups of existing ERP workflow statuses, not a second document lifecycle. */
final class Stages
{
    public static function definitions(): array
    {
        return [
            'draft' => ['label'=>'پیش‌نویس پیش‌فاکتور','color'=>'#8897ad','description'=>'پیش‌فاکتور ذخیره شده ولی وارد گردش تأیید نشده است.','valid'=>false,'preinvoice'=>['draft']],
            'pre_warehouse' => ['label'=>'پیش‌فاکتور · انبار','color'=>'#477bd9','description'=>'رزرو یا بررسی انبار، از جمله برگشت مالی به انبار.','valid'=>true,'preinvoice'=>['reserved_waiting_warehouse','warehouse_reviewing','returned_to_warehouse']],
            'pre_finance' => ['label'=>'پیش‌فاکتور · مالی','color'=>'#d6a13d','description'=>'در انتظار بررسی یا تأیید مالی پس از مرحلهٔ انبار.','valid'=>true,'preinvoice'=>['warehouse_approved_waiting_finance','finance_reviewing','pending_finance']],
            'converted' => ['label'=>'تبدیل به فاکتور','color'=>'#4a9b91','description'=>'پیش‌فاکتور تبدیل‌شده که رکورد فاکتور هم‌مشتری برای آن در داده‌ها یافت نشد؛ در صورت وجود فاکتور، وضعیت خود فاکتور ملاک است.','valid'=>false,'preinvoice'=>['converted_to_invoice']],
            'invoice_processing' => ['label'=>'فاکتور · پردازش انبار','color'=>'#9076cd','description'=>'در انتظار تأیید انبار، دریافت، صف جمع‌آوری، جمع‌آوری، مغایرت، چک نهایی یا بسته‌بندی.','valid'=>true,'invoice'=>['pending_warehouse_approval','warehouse_received','pending_collection','collecting','checking_discrepancy','final_check','packing']],
            'invoice_finance' => ['label'=>'فاکتور · تأیید مجدد مالی','color'=>'#bd874a','description'=>'در انتظار تأیید مجدد مالی فاکتور پس از اصلاح.','valid'=>true,'invoice'=>['pending_finance_reapproval']],
            'ready' => ['label'=>'آماده ارسال','color'=>'#389db8','description'=>'فاکتور آمادهٔ ارسال است؛ هنوز ارسال نشده است.','valid'=>true,'invoice'=>['ready_to_ship']],
            'shipped' => ['label'=>'ارسال شده','color'=>'#239e88','description'=>'وضعیت فاکتور ارسال‌شده است؛ این وضعیت به معنای وصول وجه نیست.','valid'=>true,'invoice'=>['shipped']],
            'returned' => ['label'=>'ارجاع به فروش','color'=>'#d47c9a','description'=>'سند برای بررسی یا اصلاح به فروشنده/اپراتور برگشته؛ به معنای لغو نیست.','valid'=>false,'preinvoice'=>['returned_to_sales'],'invoice'=>['returned_to_sales_after_collection']],
            'cancelled' => ['label'=>'لغو یا انقضا','color'=>'#bf5967','description'=>'پیش‌فاکتور لغوشده یا رزرو منقضی، یا فاکتور کنسل‌شده.','valid'=>false,'preinvoice'=>['reservation_expired','cancelled_by_warehouse','cancelled_by_finance'],'invoice'=>['not_shipped']],
            'unknown' => ['label'=>'وضعیت نامشخص','color'=>'#7b8490','description'=>'وضعیت قدیمی یا ناشناخته؛ مرحله و اعتبار آن حدس زده نمی‌شود.','valid'=>false],
        ];
    }

    public static function bucket(string $type, ?string $status): string
    {
        foreach (self::definitions() as $key=>$def) {
            if (in_array($status, $def[$type] ?? [], true)) return $key;
        }
        return 'unknown';
    }

    public static function valid(string $key): bool { return self::definitions()[$key]['valid'] ?? false; }
    public static function validKeys(): array { return array_keys(array_filter(self::definitions(), fn ($def) => $def['valid'])); }

    /** Internal SQL only: all values are static, never request input. */
    public static function caseSql(): string
    {
        $parts = [];
        foreach (self::definitions() as $key=>$def) {
            foreach (['preinvoice','invoice'] as $type) {
                if (!empty($def[$type])) {
                    $statuses = implode(',', array_map(fn ($status) => "'{$status}'", $def[$type]));
                    $parts[] = "WHEN doc_type = '{$type}' AND status IN ({$statuses}) THEN '{$key}'";
                }
            }
        }
        return 'CASE '.implode(' ', $parts)." ELSE 'unknown' END";
    }
}
