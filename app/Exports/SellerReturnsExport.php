<?php

namespace App\Exports;

use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

final class SellerReturnsExport extends DefaultValueBinder implements FromGenerator, WithCustomValueBinder, WithEvents, WithMultipleSheets, WithStrictNullComparison, WithTitle
{
    private const METRICS = [
        'مبلغ فاکتور', 'مبلغ ارسال‌شده', 'تعداد فروش', 'تعداد برگشت', 'مبلغ برگشت',
        'درصد ریالی برگشت', 'درصد تعدادی برگشت', 'مبلغ پس از برگشت', 'مبلغ سالم', 'مبلغ معیوب', 'مبلغ نامشخص',
    ];

    public function __construct(private array $report, private array $filters, private string $tab = 'sellers') {}

    public function sheets(): array
    {
        $sheets = [$this];
        if ($this->report['invoices']) {
            if (count($this->report['months'] ?? []) > 1) {
                $sheets[] = new self($this->report, $this->filters, 'months');
            }
            $sheets[] = new self($this->report, $this->filters, 'invoices');
            foreach ($this->report['invoices'] as $invoice) {
                if ($invoice['returns']) {
                    $sheets[] = new self($this->report, $this->filters, 'returns');
                    break;
                }
            }
        }

        return $sheets;
    }

    public function title(): string
    {
        return match ($this->tab) {
            'sellers' => 'خلاصه فروشندگان',
            'months' => 'خلاصه ماهانه',
            'invoices' => 'فاکتورهای فروش',
            'returns' => 'اقلام برگشتی',
        };
    }

    public function generator(): Generator
    {
        $f = $this->filters;
        yield [$this->title().'   |   مبالغ به ریال   |   تاریخ فاکتور از '.$f['date_from'].' تا '.$f['date_to']];
        yield [implode('   ·   ', array_filter([
            $f['seller_name'], $f['status_label'], 'وضعیت برگشت · '.$f['condition_label'], $f['invoice_filter_label'],
            filled($f['q'] ?? null) ? 'جست‌وجوی '.$f['q'] : null,
        ]))];
        yield ['جمع ردیف‌های نمایان'];
        yield match ($this->tab) {
            'sellers', 'months' => [$this->tab === 'months' ? 'ماه فاکتور' : 'فروشنده', 'تعداد فاکتور', 'فاکتور دارای برگشت', ...self::METRICS],
            'invoices' => ['شماره فاکتور', 'تاریخ فاکتور', 'فروشنده', 'مشتری', 'وضعیت فاکتور', ...self::METRICS],
            'returns' => ['شماره فاکتور', 'تاریخ فاکتور', 'فروشنده', 'مشتری', 'نوع سند', 'شماره برگشت', 'تاریخ برگشت',
                'وضعیت کالا', 'کالا', 'تنوع', 'تعداد برگشت', 'مبلغ برگشت', 'تعداد ردیف فروش اصلی'],
        };
        if (in_array($this->tab, ['sellers', 'months'], true)) {
            foreach ($this->report[$this->tab] as $row) {
                yield [$row['month'] ?? $row['seller'], $row['count'], $row['returned_count'], ...$this->metrics($row)];
            }

            return;
        }
        foreach ($this->report['invoices'] as $row) {
            $invoice = [(string) $row['number'], $row['date'], $row['seller'], $row['customer']];
            if ($this->tab === 'invoices') {
                yield [...$invoice, $row['status'], ...$this->metrics($row)];

                continue;
            }
            foreach ($row['returns'] as $line) {
                yield [...$invoice, $line['source'] === 'legacy' ? 'حواله انبار' : 'سند برگشت',
                    (string) $line['number'], $line['date'], match ($line['condition']) {
                        'healthy' => 'سالم', 'damaged' => 'معیوب', default => 'نامشخص',
                    }, $line['product'], $line['variant'], $line['quantity'], $line['amount'],
                    isset($line['sold_quantity']) ? (int) $line['sold_quantity'] : null];
            }
        }
    }

    private function metrics(array $row): array
    {
        return [
            $row['sales'], $row['shipped'], $row['quantity'], $row['return_quantity'], $row['return_amount'],
            $row['rate'] === null ? null : $row['rate'] / 100,
            $row['quantity_rate'] === null ? null : $row['quantity_rate'] / 100,
            $row['net'],
            ...array_map(fn ($kind) => $this->includes($kind) ? $row[$kind.'_amount'] : null,
                array_values($this->conditionColumns())),
        ];
    }

    private function conditionColumns(): array
    {
        return match ($this->tab) {
            'sellers', 'months' => ['L' => 'healthy', 'M' => 'damaged', 'N' => 'unknown'],
            'invoices' => ['N' => 'healthy', 'O' => 'damaged', 'P' => 'unknown'],
            'returns' => [],
        };
    }

    private function includes(string $kind): bool
    {
        return in_array($this->filters['condition'] ?? 'all', ['all', $kind], true);
    }

    public function bindValue(Cell $cell, $value): bool
    {
        // Identifiers keep their leading zeros. User-supplied fields are never formulas.
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event): void {
            $sheet = $event->sheet->getDelegate();
            $last = $sheet->getHighestDataRow();
            $end = $sheet->getHighestDataColumn();
            [$widths, $firstNumber, $rates] = match ($this->tab) {
                'sellers', 'months' => [[27, 12, 14, 23, 23, 14, 14, 22, 14, 14, 23, 22, 22, 21], 'B', ['I' => ['H', 'D'], 'J' => ['G', 'F']]],
                'invoices' => [[17, 16, 25, 30, 24, 23, 23, 14, 14, 22, 14, 14, 23, 22, 22, 21], 'F', ['K' => ['J', 'F'], 'L' => ['I', 'H']]],
                'returns' => [[17, 16, 25, 30, 17, 22, 16, 15, 41, 32, 14, 22, 17], 'K', []],
            };
            $sheet->setRightToLeft(true)->setShowGridlines(false);
            $sheet->freezePane($firstNumber === 'B' ? 'B5' : 'C5');
            $sheet->mergeCells("A1:{$end}1")->mergeCells("A2:{$end}2");
            if ($firstNumber !== 'B') {
                $sheet->mergeCells('A3:B3');
            }
            $sheet->getDefaultRowDimension()->setRowHeight(26);
            foreach ($widths as $index => $width) {
                $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
            }
            foreach ([1 => 30, 2 => 32, 3 => 26, 4 => 39] as $r => $height) {
                $sheet->getRowDimension($r)->setRowHeight($height);
            }
            $sheet->getStyle("A1:{$end}{$last}")->getAlignment()->setVertical('center');
            $sheet->getStyle("A1:{$end}2")->getAlignment()->setHorizontal('right')->setWrapText(true);
            $sheet->getStyle('A1')->getFont()->setSize(14)->setBold(true);
            $sheet->getStyle("A3:{$end}4")->getFont()->setBold(true);
            $sheet->getStyle("A4:{$end}4")->getAlignment()->setHorizontal('center')->setWrapText(true);
            $sheet->getStyle("A4:{$end}4")->getFill()->setFillType('solid')->getStartColor()->setRGB('E6E8EA');
            if ($last > 4) {
                $sheet->setAutoFilter("A4:{$end}{$last}");
                $sheet->getStyle("{$firstNumber}3:{$end}{$last}")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("A5:{$end}{$last}")->getBorders()->getHorizontal()->setBorderStyle('thin')->getColor()->setRGB('E4E4E4');
                $conditions = $this->conditionColumns();
                // Multiple return rows may reference the same sold line. Never sum its original quantity.
                foreach (range($firstNumber, $this->tab === 'returns' ? 'L' : $end) as $column) {
                    // A subtotal of an excluded condition would falsely imply zero returns.
                    if (isset($conditions[$column]) && ! $this->includes($conditions[$column])) {
                        continue;
                    }
                    if (isset($rates[$column])) {
                        [$numerator, $denominator] = $rates[$column];
                        // Weighted rates use visible totals, never an average of percentages.
                        $formula = "=IF({$denominator}3=0,\"\",{$numerator}3/{$denominator}3)";
                        $sheet->getStyle("{$column}3:{$column}{$last}")->getNumberFormat()->setFormatCode('0.00%');
                    } else {
                        $formula = "=SUBTOTAL(109,{$column}5:{$column}{$last})";
                    }
                    $sheet->getCell($column.'3')->setValueExplicit($formula, DataType::TYPE_FORMULA);
                }
            } else {
                $sheet->getCell('A3')->setValueExplicit('بدون نتیجه', DataType::TYPE_STRING);
            }
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(1, 4);
        }];
    }
}
