<?php

namespace Tests\Feature;

use App\Exports\TopProductsExport;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Tests\TestCase;

class TopProductsOutputTest extends TestCase
{
    private function filters(): array
    {
        return [
            'date_from' => '1405/09/01', 'date_to' => '1405/09/29',
            'scope' => 'active', 'metric' => 'velocity', 'ranking' => 'most',
            'sales' => 'sold', 'group' => 'variant', 'warehouse_name' => 'انبار مرکزی',
            'observed_days' => 17, 'through' => '2026-12-19',
        ];
    }

    private function row(): array
    {
        return [
            'code' => '00012', 'name' => '=1+2', 'variant_name' => 'سفید', 'quantity' => 40,
            'revenue' => 215000000, 'share' => null, 'stock' => 0, 'is_active' => true,
            'velocity' => 2.5, 'coverage' => 0, 'available_days' => 16, 'previous_quantity' => null,
            'buyers' => 8, 'invoice_count' => 12, 'days_sold' => 7, 'largest_share' => 25,
        ];
    }

    public function test_excel_can_be_filtered_without_converting_text_or_unknowns_to_numbers(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'top-products-');
        $binder = Cell::getValueBinder();
        try {
            $export = new TopProductsExport([$this->row()], $this->filters());
            file_put_contents($file, Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));
            Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder);
            $sheet = (new Xlsx)->load($file)->getActiveSheet();
            $this->assertTrue($sheet->getRightToLeft());
            $this->assertSame('A4:AA5', $sheet->getAutoFilter()->getRange());
            $this->assertSame('E5', $sheet->getFreezePane());
            $this->assertStringContainsString('فقط فروش فعال', $sheet->getCell('C2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('C5')->getDataType());
            $this->assertSame('=1+2', $sheet->getCell('C5')->getValue());
            $this->assertSame('00012', $sheet->getCell('N5')->getValue());
            $this->assertSame(0, $sheet->getCell('H5')->getValue());
            $this->assertSame(2.5, $sheet->getCell('U5')->getValue());
            $this->assertSame('—', $sheet->getCell('X5')->getValue());
            $this->assertSame(DataType::TYPE_FORMULA, $sheet->getCell('F3')->getDataType());
            $this->assertSame(215000000, (int) $sheet->getCell('F3')->getCalculatedValue());
        } finally {
            Cell::setValueBinder($binder);
            unlink($file);
        }
    }

    public function test_print_uses_selected_rows_and_never_renders_missing_days_as_zero(): void
    {
        Schema::create('categories', fn ($table) => $table->string('name'));
        $filters = ['sales' => 'insufficient', 'scope' => 'all', 'observed_days' => 0] + $this->filters();
        $report = [
            'rows' => [['is_active' => false, 'available_days' => null, 'velocity' => null] + $this->row()],
            'summary' => ['quantity' => 1000, 'revenue' => 900000000, 'invoices' => 800],
        ];
        $html = view('finance.top-products.print', compact('filters', 'report'))->render();
        foreach (['سابقهٔ ناکافی', 'همهٔ وضعیت‌ها', 'غیرفعال', '۲۱۵٬۰۰۰٬۰۰۰ ریال', 'هنوز روز کامل', '<td>—</td>'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringNotContainsString('۹۰۰٬۰۰۰٬۰۰۰', $html);
        $this->assertStringNotContainsString('فقط فروش فعال', $html);
    }
}
