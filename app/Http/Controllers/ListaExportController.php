<?php

namespace App\Http\Controllers;

use App\Exports\ListasExport;
use App\Services\Listas\ListaExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class ListaExportController extends Controller
{
    /**
     * Exporta las listas de un año a Excel (solo admin).
     * Si no hay listas con esos filtros responde 422 con un mensaje.
     */
    public function exportar(Request $request, ListaExportService $servicio)
    {
        $datos = $request->validate([
            'anio'                     => 'required|integer|min:1900|max:2200',
            'tipos'                    => 'nullable|array',
            'tipos.*'                  => 'in:rector,superior,decano,directivo',
            'id_claustro'              => 'nullable|integer|exists:claustros,id',
            'id_facultad'              => 'nullable|integer|exists:facultad,id',
            'incluir_no_oficializadas' => 'nullable|boolean',
            'incluir_dni'              => 'nullable|boolean',
        ]);

        $filtros = [
            'anio'                     => (int) $datos['anio'],
            'tipos'                    => !empty($datos['tipos'])
                ? array_values(array_unique($datos['tipos']))
                : ListaExportService::TIPOS,
            'id_claustro'              => $datos['id_claustro'] ?? null,
            'id_facultad'              => $datos['id_facultad'] ?? null,
            'incluir_no_oficializadas' => $request->boolean('incluir_no_oficializadas'),
            'incluir_dni'              => $request->boolean('incluir_dni'),
        ];

        $resultado = $servicio->generar($filtros, [
            'usuario' => auth()->user()->name ?? '—',
            'fecha'   => now()->format('d/m/Y H:i'),
        ]);

        if ($resultado['vacio']) {
            return $this->sinListas($filtros);
        }

        $nombreArchivo = sprintf('listas_%d_%s.xlsx', $filtros['anio'], now()->format('Ymd_Hi'));

        return Excel::download(new ListasExport($resultado), $nombreArchivo);
    }

    private function sinListas(array $filtros): JsonResponse
    {
        $mensaje = "No hay listas para exportar con esos filtros (año {$filtros['anio']}).";

        if (!$filtros['incluir_no_oficializadas']) {
            $mensaje .= ' Solo se exportan las listas oficializadas: si todavía no lo están, '
                      . 'marcá «Incluir también las no oficializadas».';
        }

        return response()->json(['error' => $mensaje], 422);
    }
}
