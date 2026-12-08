<?php

namespace App\Exports;

use App\Models\Customer;
use App\Support\{AccountStatementRow, JalaliDate};
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\{FromGenerator, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithEvents, WithStrictNullComparison};
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};

class AccountStatementExport extends DefaultValueBinder implements FromGenerator, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithEvents, WithStrictNullComparison
{
    public function __construct(
        private Customer $customer,
        private string $rangeLabel,
        private array $rangeTotals,
        private Collection $rows,
        private Collection $effectiveIds,
        private array $balances,
        private array $references,
    ) {}

    public function generator(): \Generator
    {
        yield ['گردش حساب · مبالغ به ریال', 'کد شخص', (string) ($this->customer->crm_customer_id ?: $this->customer->id), 'نام شخص', (string) $this->customer->display_name];
        yield ['بازه گزارش', $this->rangeLabel];
        yield ['مانده ابتدای بازه', null, null, null, null, $this->rangeTotals['opening']];
        yield ['تاریخ سند (شمسی)', 'شماره سند', 'شرح', 'بدهکار (ریال)', 'بستانکار (ریال)', 'مانده پس از سند (ریال)', 'اثر در مانده'];
        foreach ($this->rows as $row) {
            $document = AccountStatementRow::describe($row, $this->references);
            $description = implode("\n", array_filter([$document['description'], ...array_column($document['details'], 'text')], fn ($value) => $value !== null && $value !== ''));
            yield [
                JalaliDate::date($document['payment']?->paid_at ?: ($row->statement_date ?? $row->created_at)),
                (string) $document['reference'],
                $description,
                $row->type === 'debit' ? (int) $row->amount : 0,
                $row->type === 'credit' ? (int) $row->amount : 0,
                $this->balances[$row->id],
                $this->effectiveIds->has($row->id) ? 'مؤثر' : 'غیرمؤثر',
            ];
        }
        yield ['جمع گردش و مانده پایان بازه', null, null, $this->rangeTotals['debit'], $this->rangeTotals['credit'], $this->rangeTotals['closing']];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        // Only monetary cells may be coerced from numeric strings; identifiers and notes stay text.
        $isAmountCell = $cell->getCoordinate() === 'F3'
            || ($cell->getRow() >= 5 && in_array($cell->getColumn(), ['D', 'E', 'F'], true));

        if ($isAmountCell && is_numeric($value)) {
            $cell->setValueExplicit((int) $value, DataType::TYPE_NUMERIC);
            return true;
        }

        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);
            return true;
        }
        return parent::bindValue($cell, $value);
    }

    public function columnFormats(): array
    {
        return ['D' => '#,##0;[Red]-#,##0;0', 'E' => '#,##0;[Red]-#,##0;0', 'F' => '#,##0;[Red]-#,##0;0'];
    }

    public function columnWidths(): array
    {
        return ['A' => 28, 'B' => 30, 'C' => 64, 'D' => 23, 'E' => 23, 'F' => 28, 'G' => 18];
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => static function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            $sheet->setRightToLeft(true);
            $sheet->freezePane('A5');
            $last = $sheet->getHighestDataRow();
            $sheet->getStyle('A4:G4')->getFont()->setBold(true);
            $sheet->getStyle('A4:G4')->getFill()->setFillType('solid')->getStartColor()->setRGB('DCEAF2');
            $sheet->getStyle("A{$last}:G{$last}")->getFont()->setBold(true);
            $sheet->getStyle("C1:C{$last}")->getAlignment()->setWrapText(true);
            $sheet->getStyle('E1')->getAlignment()->setWrapText(true);
        }];
    }
}
