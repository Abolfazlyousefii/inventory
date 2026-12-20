<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\{FromGenerator, WithCustomValueBinder, WithEvents, WithStrictNullComparison, WithTitle};
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\{Cell, DataType, DefaultValueBinder};
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

final class PersonAccountDirectorySheet extends DefaultValueBinder implements FromGenerator, WithCustomValueBinder, WithEvents, WithStrictNullComparison, WithTitle
{
    public function __construct(
        private string $name, private string $caption, private array $headers,
        private array $widths, private array $sums, private \Generator $rows,
    ) {}

    public function title(): string
    {
        return $this->name;
    }

    public function generator(): \Generator
    {
        yield [$this->name.'  |  مبالغ به ریال  ·  مانده مثبت بدهکار و مانده منفی بستانکار است'];
        yield [$this->caption];
        yield ['جمع ردیف‌های نمایان'];
        yield $this->headers;
        yield from $this->rows;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        $numbers = count($this->headers) === 14 ? ['G','H','I','J','K','M'] : ['H','I','J'];
        if ($cell->getRow() >= 5 && in_array($cell->getColumn(), $numbers, true) && is_numeric($value)) {
            $cell->setValueExplicit((int) $value, DataType::TYPE_NUMERIC);
            return true;
        }
        // Preserve mobile numbers and identifiers, and never interpret user text as formulas.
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
            $end = $sheet->getHighestDataColumn();
            $last = $sheet->getHighestDataRow();
            $sheet->setRightToLeft(true)->setShowGridlines(false);
            $sheet->freezePane('C5');
            $sheet->mergeCells("A1:{$end}1")->mergeCells("A2:{$end}2")->mergeCells('A3:B3');
            $sheet->setAutoFilter("A4:{$end}{$last}");
            $sheet->getDefaultRowDimension()->setRowHeight(21);
            foreach ($this->widths as $i => $width) {
                $sheet->getColumnDimension(chr(65+$i))->setWidth($width);
            }
            $sheet->getStyle("A1:{$end}{$last}")->getAlignment()->setVertical('center');
            foreach ([1=>['183E56','FFFFFF',30], 2=>['EFF5F9','284E66',28], 3=>['DAF1EB','125747',25], 4=>['246078','FFFFFF',28]] as $r => [$bg,$fg,$height]) {
                $style = $sheet->getStyle("A{$r}:{$end}{$r}");
                $style->getFill()->setFillType('solid')->getStartColor()->setRGB($bg);
                $style->getFont()->setBold($r !== 2)->setSize($r === 1 ? 14 : 11)->getColor()->setRGB($fg);
                $sheet->getRowDimension($r)->setRowHeight($height);
            }
            $sheet->getStyle('A2')->getAlignment()->setWrapText(true);
            $sheet->getStyle("A4:{$end}4")->getAlignment()->setHorizontal('center');
            foreach ($this->sums as $col) {
                $cell = $sheet->getCell($col.'3');
                if ($last > 4) {
                    $cell->setValueExplicit("=SUBTOTAL(109,{$col}5:{$col}{$last})", DataType::TYPE_FORMULA);
                } else {
                    $cell->setValue(0);
                }
            }
            $amounts = $end === 'N' ? "G3:K{$last}" : "H3:J{$last}";
            $sheet->getStyle($amounts)->getNumberFormat()->setFormatCode('#,##0;[Red](#,##0);0');
            if ($last > 4) {
                $sheet->getStyle("A5:{$end}{$last}")->getBorders()->getHorizontal()->setBorderStyle('thin')->getColor()->setRGB('E2EBF0');
                $debit = $end === 'N' ? 'J' : 'H';
                $credit = $end === 'N' ? 'K' : 'I';
                $sheet->getStyle("{$debit}5:{$debit}{$last}")->getFont()->getColor()->setRGB('A63832');
                $sheet->getStyle("{$credit}5:{$credit}{$last}")->getFont()->getColor()->setRGB('146B58');
            }
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(1, 4);
        }];
    }
}
