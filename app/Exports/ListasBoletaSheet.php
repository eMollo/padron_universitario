<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Hoja de boleta: las listas una al lado de la otra (una columna por lista).
 * $estilos indica el estilo de cada fila: fila de Excel => ['tipo' => titulo | seccion | aviso |
 * lista | nombre | subtitulo | persona, 'columnas' => ancho del bloque al que pertenece la fila].
 */
class ListasBoletaSheet implements FromArray, WithTitle, WithStyles, WithColumnWidths
{
    private const ANCHO_COLUMNA = 46;

    public function __construct(
        private string $titulo,
        private array $filas,
        private array $estilos,
        private int $columnas
    ) {
    }

    public function array(): array
    {
        return $this->filas;
    }

    public function title(): string
    {
        return $this->titulo;
    }

    public function columnWidths(): array
    {
        $anchos = [];

        for ($i = 1; $i <= max(1, $this->columnas); $i++) {
            $anchos[Coordinate::stringFromColumnIndex($i)] = self::ANCHO_COLUMNA;
        }

        return $anchos;
    }

    public function styles(Worksheet $sheet)
    {
        $borde = [
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BFBFBF']],
            ],
        ];

        foreach ($this->estilos as $fila => $estilo) {
            $tipo   = $estilo['tipo'];
            $ultima = Coordinate::stringFromColumnIndex(max(1, $estilo['columnas']));   // ancho del bloque
            $rango  = $sheet->getStyle("A{$fila}:{$ultima}{$fila}");

            switch ($tipo) {
                case 'titulo':
                    $rango->applyFromArray([
                        'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F3A5F']],
                    ]);
                    break;

                case 'seccion':
                    $rango->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E1F2']],
                    ]);
                    break;

                case 'aviso':
                    $rango->applyFromArray([
                        'font' => ['bold' => true, 'color' => ['rgb' => 'C00000']],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FDE9E7']],
                    ]);
                    break;

                case 'lista':
                    $rango->applyFromArray($borde + [
                        'font'      => ['bold' => true],
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EDEDED']],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);
                    break;

                case 'nombre':
                    $rango->applyFromArray($borde + [
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical'   => Alignment::VERTICAL_CENTER,
                            'wrapText'   => true,
                        ],
                    ]);
                    break;

                case 'subtitulo':
                    $rango->applyFromArray($borde + [
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F2F2F2']],
                    ]);
                    break;

                case 'persona':
                    $rango->applyFromArray($borde + [
                        'alignment' => ['wrapText' => true],
                    ]);
                    break;
            }
        }

        return [];
    }
}