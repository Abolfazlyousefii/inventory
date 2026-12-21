<?php

namespace App\Exports;

use App\Support\TopProductsPresentation as Presentation;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

final class TopProductsExport extends DefaultValueBinder implements FromArray, WithCustomStartCell, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    public function __construct(private array $rows, private array $filters) {}

    public function title(): string
    {
        return 'تحلیل فروش و گردش موجودی';
    }

    public function startCell(): string
    {
        return 'A4';
    }

    public function headings(): array
    {
        // Keep the original A–M columns in place for existing imports.
        return [
            'از تاریخ ارسال', 'تا تاریخ ارسال', 'کالا', 'تنوع', 'تعداد فروش', 'فروش پس از تخفیف (ریال)',
            'سهم از معیار (%)', 'موجودی آزاد فعلی', 'دستهٔ منتخب', 'فروشندهٔ منتخب', 'معیار رتبه‌بندی',
            'نوع رتبه‌بندی', 'فاکتور بدون تاریخ ارسال در کل سوابق', 'کد', 'وضعیت فروش', 'تعداد مشتریان',
            'تعداد فاکتور', 'روزهای ارسال', 'سهم بزرگ‌ترین فاکتور از تعداد (%)', 'روزهای قابل سفارش',
            'سرعت فروش (عدد در روز)', 'پوشش موجودی (روز)', 'مرجوعی مرتبط (عدد)', 'فروش دورهٔ قبل (عدد)',
            'تعداد سفارش ارسال‌شده در روزهای پایش', 'انبار', 'دامنهٔ گزارش',
        ];
    }

    public function array(): array
    {
        $f = $this->filters;
        $metric = Presentation::order($f);
        $label = Presentation::title($f);
        $scope = Presentation::scope($f);
        if (! isset($f['scope'])) {
            $label = ($f['sales'] ?? 'sold') === 'unsold' ? 'بدون فروش (بر اساس موجودی)'
                : (($f['ranking'] ?? 'most') === 'least' ? 'کم‌فروش‌ترین‌ها' : 'پرفروش‌ترین‌ها');
        }

        return array_map(static fn (array $r): array => [
            $f['date_from'], $f['date_to'], $r['name'], $r['variant_name'], $r['quantity'], $r['revenue'],
            $r['share'] ?? '—', $r['stock'] ?? '—', $f['category_name'] ?? 'همه', $f['seller_name'] ?? 'همه',
            $metric, $label, (int) ($f['undated_invoices'] ?? 0), (string) ($r['code'] ?? ''),
            isset($r['is_active']) ? ($r['is_active'] ? 'فعال' : 'غیرفعال') : '—',
            $r['buyers'] ?? '—', $r['invoice_count'] ?? '—', $r['days_sold'] ?? '—',
            $r['largest_share'] ?? '—', $r['available_days'] ?? '—', $r['velocity'] ?? '—',
            $r['coverage'] ?? '—', $r['return_qty'] ?? '—', $r['previous_quantity'] ?? '—',
            $r['observed_quantity'] ?? '—', $f['warehouse_name'] ?? 'انبار مرکزی', $scope,
        ], $this->rows);
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if ($cell->getRow() >= 5 && in_array($cell->getColumn(), ['E', 'F', 'G', 'H', 'M', 'P', 'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', 'Y'], true) && is_numeric($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_NUMERIC);

            return true;
        }
        // Preserve leading zeros and never interpret user-entered names as formulas.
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
            $f = $this->filters;
            $last = $sheet->getHighestDataRow();
            $sheet->setRightToLeft(true)->setShowGridlines(false);
            $sheet->freezePane('E5')->setAutoFilter("A4:AA{$last}");
            $sheet->getDefaultRowDimension()->setRowHeight(23);
            $widths = [16, 16, 36, 26, 13, 23, 13, 14, 24, 24, 26, 20, 22, 18, 14, 13, 13, 13, 19, 15, 16, 15, 15, 15, 21, 20, 20];
            foreach ($widths as $i => $width) {
                $column = Coordinate::stringFromColumnIndex($i + 1);
                $dimension = $sheet->getColumnDimension($column)->setWidth($width);
                // Repeated filter details are retained, but collapsed on opening the workbook.
                if (in_array($column, ['A', 'B', 'I', 'J', 'K', 'L', 'M', 'Z', 'AA'], true)) {
                    $dimension->setVisible(false)->setOutlineLevel(1);
                }
            }
            $title = $this->title().'  |  '.Presentation::title($f).'  |  '.Presentation::order($f);
            $caption = implode('   ·   ', [
                $f['date_from'].' تا '.$f['date_to'], $f['warehouse_name'] ?? 'انبار مرکزی',
                Presentation::scope($f), 'دستهٔ '.($f['category_name'] ?? 'همه'), 'فروشندهٔ '.($f['seller_name'] ?? 'همه'),
            ]);
            $notes = [
                'C1:H1' => $title, 'C2:H2' => $caption, 'C3:D3' => 'جمع ردیف‌های نمایان',
                'N1:X1' => Presentation::monitoring($f),
                'N2:X2' => 'سرعت فروش بر اساس تاریخ سفارش‌های ارسال‌شده و حداقل ۷ روز عرضه در روزهای پایش‌شده محاسبه می‌شود.',
                'N3:X3' => 'فروش بر اساس تاریخ ارسال، پس از تخفیف و پیش از کسر مرجوعی است. خط تیره یعنی دادهٔ قابل اتکا در دسترس نیست.',
            ];
            foreach ($notes as $range => $text) {
                $sheet->mergeCells($range);
                $sheet->getCell(explode(':', $range)[0])->setValueExplicit($text, DataType::TYPE_STRING);
            }
            foreach (['E', 'F', 'H'] as $col) {
                if ($last > 4) {
                    $sheet->getCell($col.'3')->setValueExplicit(
                        "=IF(SUBTOTAL(102,{$col}5:{$col}{$last}),SUBTOTAL(109,{$col}5:{$col}{$last}),\"—\")",
                        DataType::TYPE_FORMULA
                    );
                }
            }
            $sheet->getStyle("A1:AA{$last}")->getAlignment()->setVertical('center');
            $sheet->getStyle('C1:X3')->getAlignment()->setHorizontal('right')->setWrapText(true);
            $sheet->getStyle('C1:X1')->getFont()->setSize(13)->setBold(true);
            $sheet->getStyle('C3:H3')->getFont()->setBold(true);
            $sheet->getStyle('C3:H3')->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('A4:AA4')->getFont()->setBold(true);
            $sheet->getStyle('A4:AA4')->getAlignment()->setHorizontal('center')->setWrapText(true);
            $sheet->getStyle('A4:AA4')->getFill()->setFillType('solid')->getStartColor()->setRGB('E8EAEC');
            foreach ([1 => 30, 2 => 34, 3 => 32, 4 => 49] as $row => $height) {
                $sheet->getRowDimension($row)->setRowHeight($height);
            }
            if ($last > 4) {
                $sheet->getStyle("E5:Y{$last}")->getNumberFormat()->setFormatCode('#,##0');
                foreach (['G', 'S', 'U', 'V'] as $column) {
                    $sheet->getStyle("{$column}5:{$column}{$last}")->getNumberFormat()->setFormatCode('#,##0.00');
                }
            }
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(1, 4);
        }];
    }
}
