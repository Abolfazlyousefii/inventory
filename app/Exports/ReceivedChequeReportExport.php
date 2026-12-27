<?php

namespace App\Exports;

use App\Support\SalesActivityFormat as Fmt;
use Maatwebsite\Excel\Concerns\{FromArray, WithCustomValueBinder, WithEvents, WithMultipleSheets, WithStrictNullComparison, WithTitle};
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

final class ReceivedChequeReportExport extends DefaultValueBinder implements FromArray, WithMultipleSheets, WithTitle, WithCustomValueBinder, WithEvents, WithStrictNullComparison
{
    public function __construct(private readonly array $report, private readonly string $tab = 'summary') {}

    public function sheets(): array
    {
        return [$this, new self($this->report, 'days'), new self($this->report, 'returns')];
    }

    public function title(): string
    {
        return match ($this->tab) {
            'days' => 'تقویم سررسید',
            'returns' => 'برگشتی‌های باز',
            default => 'خلاصهٔ مدیریتی',
        };
    }

    public function array(): array
    {
        $r = $this->report;
        $caption = 'چک‌های دریافتی · '.$this->title().' · '.Fmt::date($r['today']).' · مبالغ به ریال';
        $rows = [[$caption]];
        if ($this->tab === 'summary') {
            $rows[] = ['شاخص', 'از تاریخ', 'تا تاریخ', 'تعداد', 'مبلغ (ریال)'];
            $rows[] = ['سررسید ۷ روز آینده', Fmt::date($r['from']), Fmt::date($r['week_end']), $r['week']['qty'], $r['week']['amount']];
            $rows[] = ['سررسید ۳۰ روز آینده', Fmt::date($r['from']), Fmt::date($r['end']), $r['month']['qty'], $r['month']['amount']];
            $rows[] = ['برگشتی‌های باز', 'کل دورهٔ جدید', '—', $r['bounced']['qty'], $r['bounced']['amount']];
            $rows[] = ['مبلغ ۷ روز در مبلغ ۳۰ روز لحاظ شده است. سررسیدها فقط شامل چک‌های نزد شرکت و در جریان وصول هستند.'];
        } elseif ($this->tab === 'days') {
            $rows[] = ['سررسید', 'تعداد', 'نزد شرکت (ریال)', 'در جریان وصول (ریال)', 'جمع (ریال)'];
            foreach ($r['days'] as $day) {
                $rows[] = [Fmt::date($day->day), (int) $day->qty, (int) $day->total - (int) $day->deposited,
                    (int) $day->deposited, (int) $day->total];
            }
        } else {
            $rows[] = ['نام مشتری', 'کد مشتری', 'قدیمی‌ترین سررسید', 'تعداد', 'مبلغ (ریال)'];
            foreach ($r['customers'] as $person) {
                $rows[] = [$person->customer, (string) $person->client_id, Fmt::date($person->first_due),
                    (int) $person->qty, (int) $person->total];
            }
        }

        return $rows;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            $last = $sheet->getHighestDataRow();
            $sheet->setRightToLeft(true)->setShowGridlines(false)->freezePane('B3');
            $sheet->getDefaultRowDimension()->setRowHeight(23);
            $sheet->mergeCells('A1:E1');
            $sheet->getRowDimension(1)->setRowHeight(32);
            foreach (['A' => 34, 'B' => 18, 'C' => 24, 'D' => 25, 'E' => 28] as $index => $width) {
                $sheet->getColumnDimension($index)->setWidth($width);
            }
            $sheet->getStyle("A1:E$last")->getAlignment()->setVertical('center');
            foreach ([1 => ['163C55', 'FFFFFF'], 2 => ['E7F1F6', '1F455E']] as $n => [$fill, $ink]) {
                $style = $sheet->getStyle("A$n:E$n");
                $style->getFill()->setFillType('solid')->getStartColor()->setRGB($fill);
                $style->getFont()->setBold(true)->getColor()->setRGB($ink);
            }
            if ($last > 2) {
                $sheet->getStyle("B3:E$last")->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle("E3:E$last")->getFont()->setBold(true)->getColor()->setRGB($this->tab === 'returns' ? '913B48' : '126357');
                $sheet->getStyle("A2:E$last")->getBorders()->getHorizontal()->setBorderStyle('thin')->getColor()->setRGB('D6E4ED');
                if ($this->tab === 'summary') {
                    $sheet->mergeCells('A6:E6');
                    $sheet->getStyle('A6')->getAlignment()->setWrapText(true);
                    $sheet->getRowDimension(6)->setRowHeight(38);
                } else {
                    $sheet->setAutoFilter("A2:E$last");
                }
            }
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(1, 2);
        }];
    }
}
