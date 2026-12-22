<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Tabla plana: una fila por candidato. Pensada para fórmulas, filtros y tablas dinámicas.
 */
class ListasDatosSheet implements FromArray, WithTitle, WithStyles, ShouldAutoSize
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
        return 'Datos';
    }

    public function styles(Worksheet $sheet)
    {
        $columnas = count($this->filas[0]);
        $ultima   = Coordinate::stringFromColumnIndex($columnas);
        $total    = count($this->filas);

        // Encabezado
        $sheet->getStyle("A1:{$ultima}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F3A5F']],
        ]);

        // Filtros en el encabezado y encabezado fijo al desplazarse
        $sheet->setAutoFilter("A1:{$ultima}{$total}");
        $sheet->freezePane('A2');

        // Las filas con aviso (última columna) se marcan en rojo
        for ($fila = 2; $fila <= $total; $fila++) {
            if (($this->filas[$fila - 1][$columnas - 1] ?? '') !== '') {
                $sheet->getStyle("A{$fila}:{$ultima}{$fila}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'C00000']],
                ]);
            }
        }

        return [];
    }
}