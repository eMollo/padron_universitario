<?php

namespace App\Services;

use App\Models\Persona;

class PersonaBuscarService
{
    public static function ejecutar($request)
    {
        $dni = $request->input('dni');
        $apellido = $request->input('apellido');
        $nombre = $request->input('nombre');
        $anio = $request->input('anio');
        $idFacultad = $request->input('id_facultad');
        $idClaustro = $request->input('id_claustro');

        // Búsqueda de texto libre en un solo campo: DNI, apellido o nombre (ver aplicarBusquedaTexto)
        $q = $request->input('q');

        $orderBy = $request->input('order_by', 'apellido');
        $orderDir = $request->input('order', 'asc');

        //  límite sano (evita que te pidan 10000 registros)
        $porPagina = min($request->input('per_page', 15), 100);

        $query = self::buildBaseQuery(
            $dni,
            $apellido,
            $nombre,
            $anio,
            $idFacultad,
            $idClaustro
        );

        $query = self::aplicarBusquedaTexto($query, $q);

        $query = self::applyOrdering($query, $orderBy, $orderDir);

        // eager loading optimizado
        $query->with([
            'inscripciones' => function ($q) use ($anio, $idFacultad, $idClaustro) {

                if ($anio || $idFacultad || $idClaustro) {
                    $q->whereHas('padron', function ($sub) use ($anio, $idFacultad, $idClaustro) {

                        if ($anio) {
                            $sub->where('anio', $anio);
                        }

                        if ($idFacultad) {
                            $sub->where('id_facultad', $idFacultad);
                        }

                        if ($idClaustro) {
                            $sub->where('id_claustro', $idClaustro);
                        }
                    });
                }

                $q->withTrashed()
                  ->with([
                      'padron.facultad',
                      'padron.claustro',
                      'usuarioBaja'
                  ]);
            }
        ]);

        //  IMPORTANTE: esto usa automáticamente ?page=...
        $personas = $query->paginate($porPagina);

        // transformar colección
        $resultado = $personas->getCollection()->map(function ($persona) {
            return self::transformPersona($persona);
        });

        return [
            'filtros_aplicados' => [
                'q' => $q,
                'dni' => $dni,
                'apellido' => $apellido,
                'nombre' => $nombre,
                'anio' => $anio,
                'id_facultad' => $idFacultad,
                'id_claustro' => $idClaustro,
            ],
            'meta' => [
                'total' => $personas->total(),
                'por_pagina' => $personas->perPage(),
                'pagina_actual' => $personas->currentPage(),
                'ultima_pagina' => $personas->lastPage(),
            ],
            'resultado' => $resultado,
        ];
    }

    // BASE QUERY

    private static function buildBaseQuery(
        $dni,
        $apellido,
        $nombre,
        $anio,
        $idFacultad,
        $idClaustro
    ) {
        /*$query = Persona::query();

        if ($dni) {
            $query->where('dni', $dni);
        }

        if ($apellido) {
            $query->where('apellido', 'ILIKE', "%{$apellido}%");
        }

        if ($nombre) {
            $query->where('nombre', 'ILIKE', "%{$nombre}%");
        }

        // filtrar personas que tengan inscripciones válidas
        if ($anio || $idFacultad || $idClaustro) {
            $query->whereHas('inscripciones', function ($q) use ($anio, $idFacultad, $idClaustro) {

                $q->whereHas('padron', function ($sub) use ($anio, $idFacultad, $idClaustro) {

                    if ($anio) {
                        $sub->where('anio', $anio);
                    }

                    if ($idFacultad) {
                        $sub->where('id_facultad', $idFacultad);
                    }

                    if ($idClaustro) {
                        $sub->where('id_claustro', $idClaustro);
                    }
                });
            });
        }*/

        $query = Persona::query()
        ->whereHas('inscripciones', function ($q) {
            $q->whereNull('deleted_at'); 
        });

    if ($dni) {
        $query->where('dni', $dni);
    }

    if ($apellido) {
        $query->where('apellido', 'ILIKE', "%{$apellido}%");
    }

    if ($nombre) {
        $query->where('nombre', 'ILIKE', "%{$nombre}%");
    }

    // filtros adicionales
    if ($anio || $idFacultad || $idClaustro) {
        $query->whereHas('inscripciones', function ($q) use ($anio, $idFacultad, $idClaustro) {

            $q->whereNull('deleted_at'); // importante también acá

            $q->whereHas('padron', function ($sub) use ($anio, $idFacultad, $idClaustro) {

                if ($anio) {
                    $sub->where('anio', $anio);
                }

                if ($idFacultad) {
                    $sub->where('id_facultad', $idFacultad);
                }

                if ($idClaustro) {
                    $sub->where('id_claustro', $idClaustro);
                }
            });
        });
    }

        return $query;
    }

    // BÚSQUEDA DE TEXTO LIBRE (un solo campo: DNI, apellido o nombre)
    //
    // El texto se separa en palabras y la persona debe cumplirlas TODAS; cada palabra puede
    // coincidir con el apellido, con el nombre o con el DNI (con o sin puntos). Así
    // "perez", "juan perez", "perez juan" o "12.345.678" encuentran a la persona.
    // Es independiente de los filtros dni / apellido / nombre, que siguen funcionando igual
    // (los usan el comparador de padrones, las listas y la asistencia).

    private static function aplicarBusquedaTexto($query, $q)
    {
        if (!is_string($q) || trim($q) === '') {
            return $query;
        }

        $palabras = preg_split('/[\s,]+/u', mb_substr(trim($q), 0, 100), -1, PREG_SPLIT_NO_EMPTY);
        $palabras = array_slice($palabras, 0, 6);   // límite sano

        foreach ($palabras as $palabra) {
            // Los % y _ que escriba el usuario se buscan tal cual (no son comodines)
            $like    = '%' . addcslashes($palabra, '%_\\') . '%';
            $digitos = preg_replace('/\D+/', '', $palabra);

            $query->where(function ($sub) use ($like, $digitos) {
                $sub->where('apellido', 'ILIKE', $like)
                    ->orWhere('nombre', 'ILIKE', $like);

                if ($digitos !== '') {
                    $sub->orWhere('dni_normalizado', 'LIKE', '%' . $digitos . '%')
                        ->orWhere('dni', 'LIKE', $like);
                }
            });
        }

        return $query;
    }

    // ORDERING

    private static function applyOrdering($query, $orderBy, $orderDir)
    {
        $allowed = ['apellido', 'nombre', 'dni'];

        if (!in_array($orderBy, $allowed)) {
            $orderBy = 'apellido';
        }

        $query->orderBy($orderBy, $orderDir === 'desc' ? 'desc' : 'asc');

        return $query;
    }

    // TRANSFORM

    private static function transformPersona($persona)
    {
        return [
            'persona_id' => $persona->id,
            'dni' => $persona->dni,
            'apellido' => $persona->apellido,
            'nombre' => $persona->nombre,
            'inscripciones' => $persona->inscripciones->map(function ($i) {

                return [
                    'inscripcion_id' => $i->id,
                    'anio' => optional($i->padron)->anio,
                    'estado' => $i->deleted_at ? 'BAJA' : 'ACTIVA',
                    'facultad' => optional(optional($i->padron)->facultad)->sigla
                        ?? optional(optional($i->padron)->facultad)->nombre,
                    'claustro' => optional(optional($i->padron)->claustro)->nombre,
                    'sede' => optional(optional($i->padron)->sede)->nombre,
                    'legajo' => $i->legajo,
                    'motivo_baja' => $i->motivo_baja,
                    'baja_realizada_por' => optional($i->usuarioBaja)->name,
                    'fecha_baja' => $i->deleted_at,
                ];
            })->values()
        ];
    }
}

