<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class SalesDetailsExport implements FromArray, ShouldAutoSize, WithEvents, WithTitle
{
    public function __construct(
        protected array $rows,
        protected array $totals,
        protected array $meta = []
    ) {}

    public function array(): array
    {
        $sheet = [];
        $sheet[] = [$this->meta['business'] ?? 'Sales Details', '', '', '', '', '', '', '', ''];
        $sheet[] = ['Sales Details Report', '', '', '', '', '', '', '', ''];
        $sheet[] = [
            'Date range: '.($this->meta['date_range'] ?? 'All dates'),
            '',
            '',
            'Filter: '.($this->meta['filter'] ?? 'All'),
            '',
            '',
            'Generated: '.($this->meta['generated'] ?? now()->format('Y-m-d H:i')),
            '',
            '',
        ];
        $sheet[] = ['', '', '', '', '', '', '', '', ''];
        $sheet[] = ['How many sales', '', '', 'How many paid', '', '', 'How many outstanding', '', ''];
        $sheet[] = [
            (int) ($this->totals['invoice_count'] ?? 0),
            '',
            '',
            (int) ($this->totals['paid_count'] ?? 0),
            '',
            '',
            (int) ($this->totals['outstanding_count'] ?? 0),
            '',
            '',
        ];
        $sheet[] = ['How much sales', '', '', 'How much was paid', '', '', 'How much is outstanding', '', ''];
        $sheet[] = [
            (float) ($this->totals['sales'] ?? 0),
            '',
            '',
            (float) ($this->totals['paid'] ?? 0),
            '',
            '',
            (float) ($this->totals['outstanding'] ?? 0),
            '',
            '',
        ];
        $sheet[] = ['', '', '', '', '', '', '', '', ''];
        $sheet[] = ['Date', 'Invoice No', 'Customer', 'Mobile', 'Location', 'Payment Status', 'Sales', 'Paid', 'Outstanding'];

        foreach ($this->rows as $row) {
            $sheet[] = $row;
        }

        $sheet[] = [
            '',
            '',
            '',
            '',
            '',
            'TOTAL',
            (float) ($this->totals['sales'] ?? 0),
            (float) ($this->totals['paid'] ?? 0),
            (float) ($this->totals['outstanding'] ?? 0),
        ];

        return $sheet;
    }

    public function title(): string
    {
        return 'Sales Details';
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $headerRow = 10;
                $firstData = 11;
                $totalRow = $headerRow + count($this->rows) + 1;

                $sheet->mergeCells('A1:I1');
                $sheet->mergeCells('A2:I2');
                $sheet->mergeCells('A3:C3');
                $sheet->mergeCells('D3:F3');
                $sheet->mergeCells('G3:I3');

                $sheet->mergeCells('A5:C5');
                $sheet->mergeCells('D5:F5');
                $sheet->mergeCells('G5:I5');
                $sheet->mergeCells('A6:C6');
                $sheet->mergeCells('D6:F6');
                $sheet->mergeCells('G6:I6');
                $sheet->mergeCells('A7:C7');
                $sheet->mergeCells('D7:F7');
                $sheet->mergeCells('G7:I7');
                $sheet->mergeCells('A8:C8');
                $sheet->mergeCells('D8:F8');
                $sheet->mergeCells('G8:I8');

                $sheet->getStyle('A1:I1')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle('A2:I2')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '1E3A8A']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle('A3:I3')->applyFromArray([
                    'font' => ['size' => 10, 'color' => ['rgb' => '334155']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);

                $sheet->getStyle('A5:I5')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle('D5:F5')->getFill()->getStartColor()->setRGB('0F766E');
                $sheet->getStyle('G5:I5')->getFill()->getStartColor()->setRGB('B45309');

                $sheet->getStyle('A6:I6')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '0F172A']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFDBFE']]],
                ]);
                $sheet->getStyle('D6:F6')->getFill()->getStartColor()->setRGB('CCFBF1');
                $sheet->getStyle('G6:I6')->getFill()->getStartColor()->setRGB('FEF3C7');
                $sheet->getStyle('A6')->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle('D6')->getNumberFormat()->setFormatCode('#,##0');
                $sheet->getStyle('G6')->getNumberFormat()->setFormatCode('#,##0');

                $sheet->getStyle('A7:I7')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle('D7:F7')->getFill()->getStartColor()->setRGB('0F766E');
                $sheet->getStyle('G7:I7')->getFill()->getStartColor()->setRGB('B45309');

                $sheet->getStyle('A8:I8')->applyFromArray([
                    'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => '0F172A']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DBEAFE']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFDBFE']]],
                ]);
                $sheet->getStyle('D8:F8')->getFill()->getStartColor()->setRGB('CCFBF1');
                $sheet->getStyle('G8:I8')->getFill()->getStartColor()->setRGB('FEF3C7');
                $sheet->getStyle('A8')->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle('D8')->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle('G8')->getNumberFormat()->setFormatCode('#,##0.00');

                $sheet->getStyle('A'.$headerRow.':I'.$headerRow)->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                ]);

                if ($totalRow >= $firstData) {
                    $sheet->getStyle('A'.$firstData.':I'.$totalRow)->applyFromArray([
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                        'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    $sheet->getStyle('G'.$firstData.':I'.$totalRow)->getNumberFormat()->setFormatCode('#,##0.00');
                    $sheet->getStyle('G'.$firstData.':I'.$totalRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle('F'.$firstData.':F'.($totalRow - 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    for ($r = $firstData; $r < $totalRow; $r++) {
                        if (($r - $firstData) % 2 === 1) {
                            $sheet->getStyle('A'.$r.':I'.$r)->getFill()
                                ->setFillType(Fill::FILL_SOLID)
                                ->getStartColor()->setRGB('F8FAFC');
                        }
                        $status = strtolower((string) $sheet->getCell('F'.$r)->getValue());
                        if ($status === 'paid') {
                            $sheet->getStyle('F'.$r)->getFont()->getColor()->setRGB('047857');
                        } elseif (in_array($status, ['due', 'partial'], true)) {
                            $sheet->getStyle('F'.$r)->getFont()->getColor()->setRGB('B45309');
                        }
                    }
                }

                $sheet->getStyle('A'.$totalRow.':I'.$totalRow)->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D4ED8']],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle('F'.$totalRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle('G'.$totalRow.':I'.$totalRow)->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle('G'.$totalRow.':I'.$totalRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                $sheet->getRowDimension(1)->setRowHeight(24);
                $sheet->getRowDimension(2)->setRowHeight(20);
                $sheet->getRowDimension(5)->setRowHeight(20);
                $sheet->getRowDimension(6)->setRowHeight(24);
                $sheet->getRowDimension(7)->setRowHeight(20);
                $sheet->getRowDimension(8)->setRowHeight(24);
                $sheet->getRowDimension($headerRow)->setRowHeight(20);

                $sheet->freezePane('A11');
                $sheet->setAutoFilter('A'.$headerRow.':I'.max($headerRow, $totalRow - 1));
                $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
                $sheet->getPageSetup()->setFitToPage(true);
                $sheet->getPageSetup()->setFitToWidth(1);
                $sheet->getPageSetup()->setFitToHeight(0);
                $sheet->getHeaderFooter()->setOddFooter('Sales Details  |  Page &P of &N');
            },
        ];
    }
}
