<?php

namespace Tests\Feature;

use App\Exports\SellerReturnsExport;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class SellerReturnsOutputTest extends TestCase
{
    private function filters(): array
    {
        return [
            'date_from' => '1405/08/01', 'date_to' => '1405/08/30', 'seller_name' => 'همه فروشندگان',
            'status_label' => 'همه فاکتورها', 'condition' => 'healthy', 'condition_label' => 'فقط سالم', 'invoice_filter_label' => 'همه', 'q' => '00042',
        ];
    }

    private function report(): array
    {
        $stats = [
            'sales' => 25000000, 'shipped' => 25000000, 'quantity' => 20, 'return_quantity' => 2,
            'return_amount' => 1250000, 'healthy_amount' => 1250000, 'damaged_amount' => 0, 'unknown_amount' => 0,
            'net' => 23750000, 'rate' => 5, 'quantity_rate' => 10, 'count' => 1, 'returned_count' => 1,
        ];
        $seller = ['seller_id' => 8, 'seller' => 'فروشنده نمونه'] + $stats;
        $invoice = [
            'id' => 42, 'number' => '00042', 'date' => '1405/08/20', 'customer' => '=1+2', 'status' => 'ارسال شده',
            'returns' => [[
                'source' => 'document', 'document_id' => 1, 'number' => '00001', 'date' => '1405/09/21',
                'condition' => 'healthy', 'quantity' => 2, 'amount' => 1250000, 'product' => '<کالا>', 'variant' => 'سفید', 'sold_quantity' => 20,
            ]],
        ] + $seller;

        return ['summary' => $stats, 'sellers' => [$seller], 'invoices' => [$invoice]];
    }

    private function workbook(array $report, array $filters = []): Spreadsheet
    {
        $file = tempnam(sys_get_temp_dir(), 'seller-returns-');
        $binder = Cell::getValueBinder();
        try {
            $export = new SellerReturnsExport($report, $filters + $this->filters());
            file_put_contents($file, Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));
            Cell::setValueBinder(new DefaultValueBinder);

            return (new Xlsx)->load($file);
        } finally {
            Cell::setValueBinder($binder);
            unlink($file);
        }
    }

    public function test_excel_preserves_ids_and_rial_amounts_with_numeric_rates_and_filtered_totals(): void
    {
        $book = $this->workbook($this->report());
        $this->assertSame(['خلاصه فروشندگان', 'فاکتورهای فروش', 'اقلام برگشتی'], $book->getSheetNames());
        foreach ($book->getAllSheets() as $sheet) {
            $this->assertTrue($sheet->getRightToLeft());
            $this->assertStringContainsString('فقط سالم', $sheet->getCell('A2')->getValue());
        }
        $summary = $book->getSheet(0);
        $this->assertSame('A4:N5', $summary->getAutoFilter()->getRange());
        $this->assertSame(25000000, (int) $summary->getCell('D3')->getCalculatedValue());
        $this->assertEqualsWithDelta(0.05, $summary->getCell('I3')->getCalculatedValue(), 0.00001);
        $this->assertSame('0.00%', $summary->getStyle('I5')->getNumberFormat()->getFormatCode());
        $this->assertSame(0.1, $summary->getCell('J5')->getValue());
        $this->assertSame(1250000, $summary->getCell('L5')->getValue());
        $this->assertSame(1250000, (int) $summary->getCell('L3')->getCalculatedValue());
        foreach (['M5', 'N5', 'M3', 'N3'] as $cell) {
            $this->assertNull($summary->getCell($cell)->getValue());
        }
        $invoices = $book->getSheet(1);
        $this->assertSame('00042', $invoices->getCell('A5')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $invoices->getCell('D5')->getDataType());
        $this->assertSame('=1+2', $invoices->getCell('D5')->getValue());
        $this->assertSame(1250000, $invoices->getCell('J5')->getValue());
        $this->assertSame(1250000, (int) $invoices->getCell('N3')->getCalculatedValue());
        foreach (['O5', 'P5', 'O3', 'P3'] as $cell) {
            $this->assertNull($invoices->getCell($cell)->getValue());
        }
        $lines = $book->getSheet(2);
        $this->assertSame('1405/08/20', $lines->getCell('B5')->getValue());
        $this->assertSame('00001', $lines->getCell('F5')->getValue());
        $this->assertSame('1405/09/21', $lines->getCell('G5')->getValue());
        $this->assertSame('سالم', $lines->getCell('H5')->getValue());
        $this->assertSame(1250000, (int) $lines->getCell('L3')->getCalculatedValue());
        $this->assertSame(20, $lines->getCell('M5')->getValue());
        $this->assertNull($lines->getCell('M3')->getValue());
    }

    public function test_monthly_overview_uses_weighted_rates_and_is_kept_separate_from_sellers(): void
    {
        $report = $this->report();
        $report['months'] = [
            ['month' => '1405/08'] + $report['summary'],
            ['month' => '1405/09', 'sales' => 75000000, 'rate' => 0, 'return_amount' => 0, 'healthy_amount' => 0] + $report['summary'],
        ];
        $sheet = $this->workbook($report)->getSheetByName('خلاصه ماهانه');
        $this->assertSame('1405/08', $sheet->getCell('A5')->getValue());
        $this->assertSame('1405/09', $sheet->getCell('A6')->getValue());
        $this->assertEqualsWithDelta(0.0125, $sheet->getCell('I3')->getCalculatedValue(), 0.00001);
        $this->assertSame(0, $sheet->getCell('L6')->getValue());
        $this->assertSame(1250000, (int) $sheet->getCell('L3')->getCalculatedValue());
        $this->assertNull($sheet->getCell('M6')->getValue());
        $this->assertNull($sheet->getCell('N3')->getValue());
    }

    public function test_excel_keeps_true_zeroes_and_subtotals_only_for_included_conditions(): void
    {
        foreach (['damaged' => 'معیوب', 'unknown' => 'نامشخص', 'all' => 'همه'] as $filter => $label) {
            $report = $this->report();
            $kind = $filter === 'all' ? 'healthy' : $filter;
            $report['invoices'][0]['returns'][0]['condition'] = $kind;
            foreach (['sellers', 'invoices'] as $section) {
                $report[$section][0]['healthy_amount'] = 0;
                $report[$section][0][$kind.'_amount'] = 1250000;
            }
            $book = $this->workbook($report, ['condition' => $filter, 'condition_label' => $label]);
            foreach (['LMN', 'NOP'] as $index => $columns) {
                $sheet = $book->getSheet($index);
                foreach (['healthy', 'damaged', 'unknown'] as $i => $condition) {
                    $column = $columns[$i];
                    if ($filter !== 'all' && $condition !== $filter) {
                        $this->assertNull($sheet->getCell($column.'5')->getValue());
                        $this->assertNull($sheet->getCell($column.'3')->getValue());
                    } else {
                        $expected = $condition === $kind ? 1250000 : 0;
                        $this->assertSame($expected, $sheet->getCell($column.'5')->getValue());
                        $this->assertTrue($sheet->getCell($column.'3')->isFormula());
                        $this->assertSame($expected, (int) $sheet->getCell($column.'3')->getCalculatedValue());
                    }
                }
            }
        }
    }

    public function test_no_empty_worksheets_or_invented_rates(): void
    {
        $report = $this->report();
        $report['invoices'][0]['returns'] = [];
        $report['invoices'][0]['rate'] = null;
        $book = $this->workbook($report);
        $this->assertSame(2, $book->getSheetCount());
        $this->assertNull($book->getSheet(1)->getCell('K5')->getValue());
        $report['invoices'] = $report['sellers'] = [];
        $this->assertSame(1, $this->workbook($report)->getSheetCount());
    }

    public function test_print_includes_separate_sections_and_only_the_selected_rows(): void
    {
        Schema::create('categories', fn ($table) => $table->string('name'));
        $report = $this->report();
        $filters = $this->filters();
        $html = view('finance.seller-returns.print', compact('report', 'filters'))->render();
        foreach (['فقط سالم', 'فروشنده نمونه', 'اقلام برگشتی', '۰۰۰۴۲', '۱۴۰۵/۰۹/۲۱', '۱٬۲۵۰٬۰۰۰', '۵٫۰۰٪', '&lt;کالا&gt;'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringNotContainsString('<کالا>', $html);
        $this->assertStringNotContainsString('href="/invoices/', $html);
    }
}
