<?php

namespace App\Exports\IncomingMigration;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

abstract class AbstractMigrationTemplateSheet implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithTitle
{
    /**
     * @return list<array{
     *     key: string,
     *     required: bool,
     *     width: int,
     *     format?: 'text'|'date'|'number',
     *     comment: string
     * }>
     */
    abstract protected function columns(): array;

    /** @return list<mixed> */
    public function array(): array
    {
        return [];
    }

    /** @return list<string> */
    public function headings(): array
    {
        return array_map(static fn (array $col): string => $col['key'], $this->columns());
    }

    /** @return array<string, int> */
    public function columnWidths(): array
    {
        $widths = [];
        foreach ($this->columns() as $idx => $col) {
            $letter = Coordinate::stringFromColumnIndex($idx + 1);
            $widths[$letter] = $col['width'];
        }

        return $widths;
    }

    /** @return array<class-string, callable> */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $columns = $this->columns();
                $lastCol = Coordinate::stringFromColumnIndex(count($columns));

                $sheet->freezePane('A2');
                $sheet->getRowDimension(1)->setRowHeight(28);
                $sheet->setAutoFilter("A1:{$lastCol}1");

                foreach ($columns as $idx => $col) {
                    $letter = Coordinate::stringFromColumnIndex($idx + 1);
                    $coord = "{$letter}1";

                    $sheet->getStyle($coord)->applyFromArray([
                        'font' => [
                            'bold' => true,
                            'color' => ['rgb' => 'FFFFFF'],
                            'size' => 10,
                        ],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => $col['required'] ? '1E3A5F' : '475569'],
                        ],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => 'CBD5E1'],
                            ],
                        ],
                    ]);

                    $comment = $sheet->getComment($coord);
                    $comment->getText()->createTextRun(
                        ($col['required'] ? "[WAJIB]\n" : "[OPSIONAL]\n").$col['comment']
                    );
                    $comment->setWidth('260pt');
                    $comment->setHeight('85pt');

                    $format = $col['format'] ?? 'text';
                    if ($format === 'text') {
                        $sheet->getStyle("{$letter}2:{$letter}1000")
                            ->getNumberFormat()
                            ->setFormatCode(NumberFormat::FORMAT_TEXT);
                    } elseif ($format === 'date') {
                        $sheet->getStyle("{$letter}2:{$letter}1000")
                            ->getNumberFormat()
                            ->setFormatCode('yyyy-mm-dd');
                    }
                }
            },
        ];
    }
}
