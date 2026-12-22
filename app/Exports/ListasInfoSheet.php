<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Resumen del archivo: quién lo exportó, con qué filtros y los avisos a revisar.
 */
class ListasInfoSheet implements FromArray, WithTitle, WithStyles, WithColumnWidths
{
    public function __construct(private array $filas)
    {
    }

    public function array(): array
    {
        return $this->filas;
    }

    public function title(): string
    {
        return 'Info';
    }

    public function columnWidths(): array
    {
        return ['A' => 40, 'B' => 70];
    }

    public function styles(Worksheet $sheet)
    {
        foreach ($this->filas as $i => $fila) {
            $numero = $i + 1;
            $a      = (string) ($fila[0] ?? '');
            $b      = (string) ($fila[1] ?? '');

            // Títulos de sección
            if (in_array($a, ['AVISOS', 'NOTAS'], true)) {
                $sheet->getStyle("A{$numero}:B{$numero}")->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E1F2']],
                ]);
                continue;
            }

            // Filas "dato: valor": el nombre del dato en negrita
            if ($a !== '' && $b !== '') {
                $sheet->getStyle("A{$numero}")->getFont()->setBold(true);
            }
        }

        return [];
    }
}