<?php

namespace App\Services\Listas;

use App\Models\Claustro;
use App\Models\Facultad;
use App\Models\Lista;

/**
 * Arma los datos de la exportación de listas a Excel:
 *  - 'datos':  tabla plana, una fila por candidato (sirve para fórmulas, filtros y tablas dinámicas)
 *  - 'hojas':  una hoja por tipo (y claustro) con las listas una al lado de la otra, como en la boleta
 *  - 'info':   resumen del archivo (quién lo exportó, filtros, avisos)
 */
class ListaExportService
{
    // Orden en que aparecen los tipos en el archivo
    public const TIPOS = ['rector', 'superior', 'decano', 'directivo'];

    private const ETIQUETA_TIPO = [
        'rector'    => 'Rector',
        'superior'  => 'Consejo Superior',
        'decano'    => 'Decano',
        'directivo' => 'Consejo Directivo',
    ];

    // Cómo se llama en la boleta el titular y el suplente de cada tipo de lista
    private const CARGOS = [
        'rector'    => ['Rector/a', 'Vicerrector/a'],
        'decano'    => ['Decano/a', 'Vicedecano/a'],
        'superior'  => ['Titular', 'Suplente'],
        'directivo' => ['Titular', 'Suplente'],
    ];

    private const ETIQUETA_ESTADO = [
        'cargada'          => 'Cargada',
        'avales_faltantes' => 'Avales faltantes',
        'oficializada'     => 'Oficializada',
    ];

    private array $nombresHojaUsados = [];

    public function __construct(private ListaValidationService $validador)
    {
    }

    /**
     * $filtros: anio, tipos[], id_claustro, id_facultad, incluir_no_oficializadas, incluir_dni
     * $meta:    usuario, fecha (texto) — solo para la hoja Info
     */
    public function generar(array $filtros, array $meta): array
    {
        // 'datos' e 'info' son nombres reservados de hoja
        $this->nombresHojaUsados = ['datos', 'info'];

        $items = $this->cargarListas($filtros);

        if (empty($items)) {
            return ['vacio' => true];
        }

        return [
            'vacio' => false,
            'datos' => $this->filasDatos($items, $filtros['incluir_dni']),
            'hojas' => $this->hojasBoleta($items),
            'info'  => $this->filasInfo($items, $filtros, $meta),
        ];
    }


    // CONSULTA Y NORMALIZACIÓN

    private function cargarListas(array $f): array
    {
        $query = Lista::with([
                'facultad:id,nombre',
                'claustro:id,nombre',
                'postulantes' => fn($q) => $q->orderBy('tipo')->orderBy('orden'),
                'postulantes.persona:id,apellido,nombre,dni',
            ])
            ->where('anio', $f['anio'])
            ->whereIn('tipo', $f['tipos']);

        // Listas eliminadas (soft delete): el modelo ya las excluye

        if (!$f['incluir_no_oficializadas']) {
            $query->where('estado_lista', 'oficializada');
        }

        // Los filtros de claustro y facultad solo aplican a las listas que tienen ese dato:
        // Rector y Decano no tienen claustro; Rector y Consejo Superior no tienen facultad.
        if (!empty($f['id_claustro'])) {
            $query->where(fn($q) => $q->whereNull('id_claustro')->orWhere('id_claustro', $f['id_claustro']));
        }

        if (!empty($f['id_facultad'])) {
            $query->where(fn($q) => $q->whereNull('id_facultad')->orWhere('id_facultad', $f['id_facultad']));
        }

        $minimos = [];   // evita repetir la consulta de reglas por cada lista
        $items   = [];

        foreach ($query->get() as $lista) {
            $clave = $lista->tipo . '|' . ($lista->id_claustro ?? '');

            if (!array_key_exists($clave, $minimos)) {
                try {
                    $minimos[$clave] = $this->validador
                        ->reglasDeLista($lista->tipo, $lista->id_claustro)['min_titulares'];
                } catch (\Throwable $e) {
                    $minimos[$clave] = null;
                }
            }

            $items[] = $this->normalizar($lista, $minimos[$clave]);
        }

        $orden = array_flip(self::TIPOS);

        usort($items, fn($a, $b) =>
            [$orden[$a['tipo']], $a['id_claustro'] ?? 0, $a['facultad'] ?? '', $a['numero'] ?? PHP_INT_MAX]
            <=>
            [$orden[$b['tipo']], $b['id_claustro'] ?? 0, $b['facultad'] ?? '', $b['numero'] ?? PHP_INT_MAX]
        );

        return $items;
    }

    private function normalizar(Lista $l, ?int $minTitulares): array
    {
        $mapear = fn($p) => [
            'orden'    => $p->orden,
            'apellido' => $p->persona->apellido ?? '',
            'nombre'   => $p->persona->nombre ?? '',
            'dni'      => $p->persona->dni ?? '',
        ];

        $titulares = $l->postulantes->where('tipo', 'titular')->sortBy('orden')->map($mapear)->values()->all();
        $suplentes = $l->postulantes->where('tipo', 'suplente')->sortBy('orden')->map($mapear)->values()->all();

        return [
            'id'            => $l->id,
            'anio'          => $l->anio,
            'tipo'          => $l->tipo,
            'numero'        => $l->numero,
            'nombre'        => $l->nombre,
            'sigla'         => $l->sigla,
            'estado'        => $l->estado_lista,
            'id_claustro'   => $l->id_claustro,
            'claustro'      => $l->claustro->nombre ?? null,
            'id_facultad'   => $l->id_facultad,
            'facultad'      => $l->facultad->nombre ?? null,
            'titulares'     => $titulares,
            'suplentes'     => $suplentes,
            'min_titulares' => $minTitulares,
            'faltan'        => $minTitulares !== null ? max(0, $minTitulares - count($titulares)) : 0,
        ];
    }

    
    // HOJA "DATOS": una fila por candidato

    private function filasDatos(array $items, bool $conDni): array
    {
        $encabezado = [
            'Año', 'Tipo', 'Claustro', 'Unidad electoral', 'N° lista', 'Nombre de la lista', 'Sigla',
            'Estado', 'Condición', 'Cargo en la boleta', 'Orden', 'Apellido', 'Nombre', 'Apellido y nombre',
        ];

        if ($conDni) {
            $encabezado[] = 'DNI';
        }

        $encabezado[] = 'Aviso';

        $filas = [$encabezado];

        foreach ($items as $l) {
            [$cargoTitular, $cargoSuplente] = self::CARGOS[$l['tipo']];

            $aviso = $l['faltan'] > 0
                ? sprintf('TITULARES INCOMPLETOS (%d de %d)', count($l['titulares']), $l['min_titulares'])
                : '';

            $grupos = [
                ['Titular', $cargoTitular, $l['titulares']],
                ['Suplente', $cargoSuplente, $l['suplentes']],
            ];

            $hayPersonas = false;

            foreach ($grupos as [$condicion, $cargo, $personas]) {
                foreach ($personas as $p) {
                    $hayPersonas = true;

                    $fila = [
                        $l['anio'],
                        self::ETIQUETA_TIPO[$l['tipo']],
                        $l['claustro'] ?? '',
                        $l['facultad'] ?? '',
                        $l['numero'],
                        $l['nombre'],
                        $l['sigla'] ?? '',
                        $this->etiquetaEstado($l['estado']),
                        $condicion,
                        $cargo,
                        $p['orden'],
                        $p['apellido'],
                        $p['nombre'],
                        $this->apellidoNombre($p),
                    ];

                    if ($conDni) {
                        $fila[] = $p['dni'];
                    }

                    $fila[] = $aviso;
                    $filas[] = $fila;
                }
            }

            // Una lista sin ningún postulante no debe desaparecer en silencio
            if (!$hayPersonas) {
                $fila = [
                    $l['anio'], self::ETIQUETA_TIPO[$l['tipo']], $l['claustro'] ?? '', $l['facultad'] ?? '',
                    $l['numero'], $l['nombre'], $l['sigla'] ?? '', $this->etiquetaEstado($l['estado']),
                    '', '', '', '', '', '',
                ];

                if ($conDni) {
                    $fila[] = '';
                }

                $fila[] = 'SIN POSTULANTES';
                $filas[] = $fila;
            }
        }

        return $filas;
    }

    
    // HOJAS POR BOLETA: las listas una al lado de la otra

    private function hojasBoleta(array $items): array
    {
        $hojas = [];

        $deTipo = fn(string $tipo) => array_values(array_filter($items, fn($l) => $l['tipo'] === $tipo));

        // Rector: una hoja con un único bloque
        $rector = $deTipo('rector');

        if ($rector) {
            $hojas[] = $this->hoja('Rector', [
                $this->bloque('TODA LA UNIVERSIDAD', 'RECTOR/A - VICERRECTOR/A', 'rector', $rector),
            ]);
        }

        // Consejo Superior: una hoja por claustro
        foreach ($this->agrupar($deTipo('superior'), fn($l) => $l['claustro'] ?? 'Sin claustro') as $claustro => $listas) {
            $hojas[] = $this->hoja("Superior - {$claustro}", [
                $this->bloque(mb_strtoupper($claustro), 'CONSEJO SUPERIOR', 'superior', $listas),
            ]);
        }

        // Decano: una hoja, con un bloque por unidad electoral
        $decano = $deTipo('decano');

        if ($decano) {
            $bloques = [];

            foreach ($this->agrupar($decano, fn($l) => $l['facultad'] ?? 'Sin unidad electoral') as $facultad => $listas) {
                $bloques[] = $this->bloque(mb_strtoupper($facultad), 'DECANO/A - VICEDECANO/A', 'decano', $listas);
            }

            $hojas[] = $this->hoja('Decano', $bloques);
        }

        // Consejo Directivo: una hoja por claustro, con un bloque por unidad electoral
        foreach ($this->agrupar($deTipo('directivo'), fn($l) => $l['claustro'] ?? 'Sin claustro') as $claustro => $delClaustro) {
            $bloques = [];

            foreach ($this->agrupar($delClaustro, fn($l) => $l['facultad'] ?? 'Sin unidad electoral') as $facultad => $listas) {
                $bloques[] = $this->bloque(
                    mb_strtoupper($claustro) . ' — ' . mb_strtoupper($facultad),
                    'CONSEJO DIRECTIVO',
                    'directivo',
                    $listas
                );
            }

            $hojas[] = $this->hoja("Directivo - {$claustro}", $bloques);
        }

        return $hojas;
    }

    /**
     * Un bloque = una boleta (o la parte de una boleta): listas en columnas, de izquierda a derecha.
     * Devuelve las filas y, por cada fila, qué estilo lleva (la hoja de Excel lo aplica).
     */
    private function bloque(string $titulo, string $seccion, string $tipo, array $listas): array
    {
        $columnas = count($listas);
        $filas    = [];
        $estilos  = [];

        $agregar = function (array $celdas, string $estilo) use (&$filas, &$estilos, $columnas) {
            $filas[]                    = array_pad(array_values($celdas), $columnas, '');
            $estilos[count($filas) - 1] = $estilo;
        };

        $agregar([$titulo], 'titulo');
        $agregar([$seccion], 'seccion');

        // Aviso visible si alguna lista tiene menos titulares de los requeridos
        $avisos = [];

        foreach ($listas as $l) {
            if ($l['faltan'] > 0) {
                $avisos[] = sprintf(
                    'Lista N° %s: titulares incompletos (%d de %d)',
                    $l['numero'] ?? '?',
                    count($l['titulares']),
                    $l['min_titulares']
                );
            }
        }

        if ($avisos) {
            $agregar(['ATENCIÓN — ' . implode(' · ', $avisos)], 'aviso');
        }

        $agregar(array_map(fn($l) => 'LISTA N° ' . ($l['numero'] ?? '?'), $listas), 'lista');
        $agregar(array_map(fn($l) => $l['nombre'], $listas), 'nombre');

        // En Rector y Decano las etiquetas son el cargo; en los consejos, TITULARES / SUPLENTES
        $conEtiquetaDeCargo = in_array($tipo, ['rector', 'decano'], true);

        [$cargoTitular, $cargoSuplente] = self::CARGOS[$tipo];

        $etiquetaTitulares = $conEtiquetaDeCargo ? mb_strtoupper($cargoTitular) : 'TITULARES';
        $etiquetaSuplentes = $conEtiquetaDeCargo ? mb_strtoupper($cargoSuplente) : 'SUPLENTES';

        // En los consejos los candidatos van numerados ("1. APELLIDO, NOMBRE"), como en la boleta
        $numerar = !$conEtiquetaDeCargo;

        foreach ([[$etiquetaTitulares, 'titulares'], [$etiquetaSuplentes, 'suplentes']] as [$etiqueta, $clave]) {
            $agregar(array_fill(0, $columnas, $etiqueta), 'subtitulo');

            $cantidad = max(array_map(fn($l) => count($l[$clave]), $listas));

            for ($i = 0; $i < $cantidad; $i++) {
                $celdas = [];

                foreach ($listas as $l) {
                    $p = $l[$clave][$i] ?? null;

                    $celdas[] = $p === null
                        ? ''
                        : ($numerar ? $p['orden'] . '. ' : '') . $this->apellidoNombre($p);
                }

                $agregar($celdas, 'persona');
            }
        }

        return ['filas' => $filas, 'estilos' => $estilos, 'columnas' => $columnas];
    }

    // Une los bloques de una hoja, con dos filas en blanco entre uno y otro
    private function hoja(string $titulo, array $bloques): array
    {
        $filas    = [];
        $estilos  = [];
        $columnas = 1;

        foreach ($bloques as $i => $b) {
            if ($i > 0) {
                $filas[] = [''];
                $filas[] = [''];
            }

            $base = count($filas);

            foreach ($b['filas'] as $fila) {
                $filas[] = $fila;
            }

            // El formato se aplica solo al ancho de cada bloque (no al de toda la hoja)
            foreach ($b['estilos'] as $k => $estilo) {
                $estilos[$base + $k + 1] = [          // las filas de Excel empiezan en 1
                    'tipo'     => $estilo,
                    'columnas' => $b['columnas'],
                ];
            }

            $columnas = max($columnas, $b['columnas']);
        }

        return [
            'titulo'   => $this->nombreHoja($titulo),
            'filas'    => $filas,
            'estilos'  => $estilos,
            'columnas' => $columnas,
        ];
    }

    
    // HOJA "INFO"

    private function filasInfo(array $items, array $f, array $meta): array
    {
        $claustro = !empty($f['id_claustro']) ? (Claustro::find($f['id_claustro'])->nombre ?? '—') : 'Todos';
        $facultad = !empty($f['id_facultad']) ? (Facultad::find($f['id_facultad'])->nombre ?? '—') : 'Todas';

        $tipos = implode(', ', array_map(
            fn($t) => self::ETIQUETA_TIPO[$t],
            array_values(array_intersect(self::TIPOS, $f['tipos']))
        ));

        $candidatos = 0;

        foreach ($items as $l) {
            $candidatos += count($l['titulares']) + count($l['suplentes']);
        }

        $filas = [
            ['Exportado por', $meta['usuario']],
            ['Fecha y hora', $meta['fecha']],
            ['Año', $f['anio']],
            ['Tipos incluidos', $tipos],
            ['Claustro', $claustro],
            ['Unidad electoral', $facultad],
            ['Listas incluidas', $f['incluir_no_oficializadas'] ? 'Todas (también las no oficializadas)' : 'Solo oficializadas'],
            ['Cantidad de listas', count($items)],
            ['Cantidad de candidatos', $candidatos],
            ['', ''],
            ['AVISOS', ''],
        ];

        $avisos = [];

        foreach ($items as $l) {
            $donde = self::ETIQUETA_TIPO[$l['tipo']]
                . ($l['claustro'] ? ', ' . $l['claustro'] : '')
                . ($l['facultad'] ? ', ' . $l['facultad'] : '');

            $cual = 'Lista N° ' . ($l['numero'] ?? '?') . ' (' . $donde . ')';

            if ($l['faltan'] > 0) {
                $avisos[] = "{$cual}: titulares incompletos (" . count($l['titulares']) . " de {$l['min_titulares']}).";
            }

            if (empty($l['titulares']) && empty($l['suplentes'])) {
                $avisos[] = "{$cual}: no tiene postulantes cargados.";
            }

            if ($l['estado'] !== 'oficializada') {
                $avisos[] = "{$cual}: estado «" . $this->etiquetaEstado($l['estado']) . '», todavía no oficializada.';
            }
        }

        if (empty($avisos)) {
            $filas[] = ['Sin avisos', ''];
        }

        foreach ($avisos as $aviso) {
            $filas[] = [$aviso, ''];
        }

        $filas[] = ['', ''];
        $filas[] = ['NOTAS', ''];
        $filas[] = ['Los tratamientos de la boleta (DECANO/DECANA, VICEDECANA/VICEDECANO, etc.) hay que ajustarlos a mano: el sistema no registra el género.', ''];
        $filas[] = ['Los títulos, fechas y el diseño de la boleta no vienen del sistema.', ''];

        return $filas;
    }


    // UTILIDADES

    private function agrupar(array $items, callable $clave): array
    {
        $grupos = [];

        foreach ($items as $item) {
            $grupos[$clave($item)][] = $item;
        }

        return $grupos;
    }

    private function apellidoNombre(array $p): string
    {
        return trim($p['apellido'] . ', ' . $p['nombre'], ' ,');
    }

    private function etiquetaEstado(?string $estado): string
    {
        return self::ETIQUETA_ESTADO[$estado] ?? ucfirst(str_replace('_', ' ', (string) $estado));
    }

    // Nombre de hoja válido para Excel: máximo 31 caracteres, sin []:*?/\ y sin repetirse
    private function nombreHoja(string $titulo): string
    {
        $limpio = trim(preg_replace('/[\[\]\:\*\?\/\\\\]/u', '', $titulo));
        $limpio = mb_substr($limpio !== '' ? $limpio : 'Hoja', 0, 31);

        $base = $limpio;
        $n    = 2;

        while (in_array(mb_strtolower($limpio), $this->nombresHojaUsados, true)) {
            $sufijo = " ({$n})";
            $limpio = mb_substr($base, 0, 31 - mb_strlen($sufijo)) . $sufijo;
            $n++;
        }

        $this->nombresHojaUsados[] = mb_strtolower($limpio);

        return $limpio;
    }
}

