<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Exportación de listas a Excel: hoja "Datos" (una fila por candidato), una hoja por
 * boleta (listas una al lado de la otra) y una hoja "Info" con el resumen y los avisos.
 */
class ListasExport implements WithMultipleSheets
{
    public function __construct(private array $datos)
    {
    }

    public function sheets(): array
    {
        $hojas = [new ListasDatosSheet($this->datos['datos'])];

        foreach ($this->datos['hojas'] as $hoja) {
            $hojas[] = new ListasBoletaSheet(
                $hoja['titulo'],
                $hoja['filas'],
                $hoja['estilos'],
                $hoja['columnas']
            );
        }

        $hojas[] = new ListasInfoSheet($this->datos['info']);

        return $hojas;
    }
}