<?php

namespace App\Exports;

use App\Services\InvoiceFlowReportService;
use App\Support\JalaliDate;
use Maatwebsite\Excel\Concerns\{FromArray, WithHeadings, ShouldAutoSize, WithCustomValueBinder};
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};

final class InvoiceFlowExport extends DefaultValueBinder implements FromArray, WithHeadings, ShouldAutoSize, WithCustomValueBinder
{
    public function __construct(private array $rows, private array $filters, private string $asOf) {}
    public function headings(): array { return ['شروع بازه ورود','پایان بازه ورود','نتیجه تا','شماره فاکتور','مشتری','فروشنده','اولین ورود ثبت‌شده انبار','گروه مسیر','وضعیت فعلی','تعداد نوبت تأیید مجدد','ساعت تا اولین صف ارسال','مبلغ فعلی (ریال)','دلایل ارجاع','توضیحات ارجاع']; }
    public function array(): array
    {
        return array_map(fn($r)=>[$this->filters['date_from'],$this->filters['date_to'],$this->asOf,$r['uuid'],$r['customer_name'],$r['seller_name'],JalaliDate::dateTime($r['entered_at']),InvoiceFlowReportService::GROUPS[$r['group']],\App\Models\Invoice::statusLabels()[$r['status']]??$r['status'],count($r['referrals']),$r['hours'],$r['total'],implode('؛ ',array_map(fn($e)=>InvoiceFlowReportService::REASONS[$e['reason']],$r['referrals'])),implode('؛ ',array_filter(array_column($r['referrals'],'reason_note')))],$this->rows);
    }
    public function bindValue(Cell $cell, $value): bool
    {
        if(is_string($value)){ $cell->setValueExplicit($value,DataType::TYPE_STRING); return true; }
        return parent::bindValue($cell,$value);
    }
}
