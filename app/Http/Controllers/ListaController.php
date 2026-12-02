<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\Lista;
use App\Models\ListaPostulante;
use App\Models\Persona;
use App\Models\Inscripcion;
use App\Models\Padron;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\ListaAuditoria;

use App\Services\Listas\ListaCreationService;
use App\Services\Listas\ListaNumberService;
use App\Services\Listas\ListaValidationService;
use Illuminate\Http\JsonResponse;

class ListaController extends Controller
{
    // Largo mínimo del motivo para guardar una lista con titulares incompletos
    private const MOTIVO_EXCEPCION_MIN = 15;

    protected ListaCreationService $creationService;

    public function __construct(ListaCreationService $creationService){
        $this->creationService = $creationService;
    }

    //Listar todas las listas

    public function index(Request $request): JsonResponse {
        $query = Lista::with([
            'apoderado',
            'postulantes.persona',
            'facultad',
            'claustro'
        ])
        ->orderByDesc('anio')
        ->orderBy('tipo')
        ->orderBy('numero');

        if ($request->filled('anio')) {
            $query->where('anio', (int) $request->anio);
        }

        return response()->json($query->get());
    }

    //Ver una lista

    public function show($id): JsonResponse {
        $lista = Lista::with([
            'apoderado',
            'postulantes' => fn($q) => $q->orderBy('tipo')->orderBy('orden'),
            'postulantes.persona',
            'facultad',
            'claustro',
            'avales',
            'avales.persona',
        ])->find($id);

        if (!$lista) {
            return response()->json([
                'message' => 'Lista no encontrada'
            ], 404);
        }

        // Para Consejo Superior: enriquecer cada postulante con la facultad
        // de su inscripción activa en el mismo año y claustro de la lista.
        if ($lista->tipo === 'superior' && $lista->id_claustro) {
            $idsPersonas = $lista->postulantes->pluck('id_persona');

            // Una sola query: inscripciones activas del año+claustro para estas personas
            $facultadesPorPersona = \App\Models\Inscripcion::query()
                ->join('padrones', 'inscripciones.id_padron', '=', 'padrones.id')
                ->join('facultad', 'padrones.id_facultad', '=', 'facultad.id')
                ->whereIn('inscripciones.id_persona', $idsPersonas)
                ->where('padrones.anio', $lista->anio)
                ->where('padrones.id_claustro', $lista->id_claustro)
                ->whereNull('inscripciones.deleted_at')
                ->select(
                    'inscripciones.id_persona',
                    'facultad.nombre as facultad_nombre'
                )
                ->get()
                ->keyBy('id_persona');

            $lista->postulantes->each(function ($postulante) use ($facultadesPorPersona) {
                $postulante->facultad_nombre =
                    $facultadesPorPersona[$postulante->id_persona]->facultad_nombre ?? null;
            });
        }

        // Reglas de cantidad y aviso si la lista tiene menos titulares de los requeridos
        try {
            $reglas = app(\App\Services\Listas\ListaValidationService::class)
                ->reglasDeLista($lista->tipo, $lista->id_claustro);

            $cantTitulares = $lista->postulantes->where('tipo', 'titular')->count();

            $lista->setAttribute('reglas', $reglas);
            $lista->setAttribute('titulares_faltantes', max(0, $reglas['min_titulares'] - $cantTitulares));
        } catch (\Throwable $e) {
            $lista->setAttribute('reglas', null);
            $lista->setAttribute('titulares_faltantes', 0);
        }

        $lista->setAttribute('ultima_excepcion', $this->ultimaExcepcion($lista->id));

        return response()->json($lista);
    }

    // Historial de cambios de una lista (solo admin)
    public function auditoria($id): JsonResponse {
        $entradas = ListaAuditoria::with('usuario:id,name')
            ->where('id_lista', $id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn($e) => [
                'id'         => $e->id,
                'accion'     => $e->accion,
                'motivo'     => $e->motivo,
                'resumen'    => $e->resumen ?? [],
                'usuario'    => $e->usuario?->name,
                'created_at' => $e->created_at,
            ]);

        return response()->json($entradas);
    }

    //Crear una lista

    public function store(Request $request): JsonResponse {
        $request->validate([
            'anio' => 'required|integer',
            'tipo' => ['required', 'string', Rule::in(['superior','directivo','decano','rector'])],
            'nombre' => 'required|string|max:90',
            'sigla' => 'nullable|string|max:13',

            'modo_carga' => ['nullable', 'string', Rule::in(['normal', 'historica'])],
            'numero' => 'nullable|integer|min:1',
            
            'id_claustro' => 'required_if:tipo,superior,directivo|nullable|exists:claustros,id',
            'id_facultad' => 'required_if:tipo,directivo,decano|nullable|exists:facultad,id',
            

            'apoderado' => 'required|array',
            'apoderado.dni' => 'required|string',
            'apoderado.nombre' => 'required|string',
            'apoderado.apellido' => 'required|string',
            'apoderado.telefono' => 'nullable|string',
            'apoderado.email' => 'nullable|email',

            'postulantes.titulares' => 'required|array',
            'postulantes.titulares.*.dni' => 'required|string',
            #'postulantes.titulares.*.legajo' => 'nullable|string',

            'postulantes.suplentes' => 'nullable|array',
            'postulantes.suplentes.*.dni' => 'required|string',
            #'postulantes.suplentes.*.legajo' => 'nullable|string',
        ]);

        $resultado = $this->creationService->create($request->all());

        if (!$resultado['ok']) {

            $status = $resultado['status'] ?? 500;

            return response()->json([
                'error' => $resultado['error'],
                'details' => $resultado['details'] ?? []
            ], $status);
        }

        return response()->json([
            'message' => 'Lista creada exitosamente',
            'lista' => $resultado['lista']
        ], 201);
    }

    // Editar una lista (nombre, sigla, apoderado, postulantes)
    public function update(Request $request, $id): JsonResponse {
        $lista = Lista::with([
            'apoderado',
            'postulantes',
        ])->find($id);

        if (!$lista) {
            return response()->json(['message' => 'Lista no encontrada'], 404);
        }

        $request->validate([
            'nombre'   => 'required|string|max:90',
            'sigla'    => 'nullable|string|max:13',

            'apoderado'            => 'required|array',
            'apoderado.dni'        => 'required|string',
            'apoderado.nombre'     => 'required|string',
            'apoderado.apellido'   => 'required|string',
            'apoderado.telefono'   => 'nullable|string',
            'apoderado.email'      => 'nullable|email',

            'postulantes.titulares'       => 'required|array',
            'postulantes.titulares.*.dni' => 'required|string',
            'postulantes.suplentes'       => 'nullable|array',
            'postulantes.suplentes.*.dni' => 'required|string',

            // Excepción: guardar la lista con menos titulares de los requeridos
            'excepcion_titulares' => 'sometimes|boolean',
            'motivo_excepcion'    => 'nullable|string|max:500',
        ]);

        // ---- Excepción: titulares incompletos ----
        // Los titulares deben estar siempre completos. La única forma de guardar una lista
        // con menos es autorizarlo expresamente e indicar el motivo; queda en el registro
        // de auditoría con el usuario, la fecha y el antes/después.
        try {
            $reglas = app(\App\Services\Listas\ListaValidationService::class)
                ->reglasDeLista($lista->tipo, $lista->id_claustro);
        } catch (\Throwable $e) {
            return response()->json([
                'error' => 'No se pudieron determinar las reglas de la lista: ' . $e->getMessage(),
            ], 422);
        }

        $cantTitulares = count($request->input('postulantes.titulares', []));
        $faltan        = $cantTitulares < $reglas['min_titulares'];
        $autorizada    = $request->boolean('excepcion_titulares');
        $motivo        = trim((string) $request->input('motivo_excepcion', ''));
        $esExcepcion   = $faltan && $autorizada;

        if ($faltan && !$autorizada) {
            return response()->json([
                'error' => "La lista quedaría con {$cantTitulares} titulares y se requieren {$reglas['min_titulares']}. "
                         . 'Si corresponde una excepción, habilitala en el panel «Excepción: titulares incompletos» e indicá el motivo.',
            ], 422);
        }

        if ($esExcepcion && mb_strlen($motivo) < self::MOTIVO_EXCEPCION_MIN) {
            return response()->json([
                'error' => 'Para guardar la lista con titulares incompletos tenés que indicar el motivo (mínimo '
                         . self::MOTIVO_EXCEPCION_MIN . ' caracteres).',
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Foto de la lista antes de cambiarla (para el registro de auditoría)
            $antes = $this->snapshotLista($lista->id);

            // 1. Nombre y sigla
            $lista->nombre = $request->nombre;
            $lista->sigla  = $request->sigla;
            $lista->save();

            // 2. Apoderado: buscar o crear por DNI, luego actualizar datos
            $apoderadoData = $request->apoderado;
            $apoderado = Persona::firstOrNew([
                'dni_normalizado' => \App\Support\DniNormalizer::normalizar($apoderadoData['dni'])
            ]);
            $apoderado->nombre    = $apoderadoData['nombre'];
            $apoderado->apellido  = $apoderadoData['apellido'];
            $apoderado->dni       = $apoderadoData['dni'];
            $apoderado->telefono  = $apoderadoData['telefono'] ?? null;
            $apoderado->email     = $apoderadoData['email']    ?? null;
            $apoderado->save();

            $lista->id_apoderado = $apoderado->id;
            $lista->save();

            // 3. Postulantes: reemplazar titulares y suplentes
            // Usamos el mismo servicio de validación para verificar que
            // los DNIs pertenezcan al padrón habilitado.
            $validacion = app(\App\Services\Listas\ListaValidationService::class)
                ->validateAll([
                    'anio'             => $lista->anio,
                    'tipo'             => $lista->tipo,
                    'id_claustro'      => $lista->id_claustro,
                    'id_facultad'      => $lista->id_facultad,
                    'postulantes'      => $request->postulantes,
                    'id_lista_excluir' => $lista->id, // excluir esta lista del chequeo de conflictos
                    'permitir_titulares_incompletos' => $esExcepcion,
                ]);

            if (!$validacion['ok']) {
                DB::rollBack();
                return response()->json([
                    'error'   => 'Error en la validación de postulantes',
                    'details' => $validacion['errors'] ?? [],
                ], 422);
            }

            // Borrar postulantes actuales y reemplazar
            ListaPostulante::where('id_lista', $lista->id)->delete();

            foreach (['titulares', 'suplentes'] as $tipoPostulante) {
                $tipo_key = $tipoPostulante === 'titulares' ? 'titular' : 'suplente';
                foreach ($request->postulantes[$tipoPostulante] ?? [] as $index => $item) {
                    $persona = Persona::where(
                        'dni_normalizado',
                        \App\Support\DniNormalizer::normalizar($item['dni'])
                    )->first();

                    if ($persona) {
                        ListaPostulante::create([
                            'id_lista'  => $lista->id,
                            'id_persona' => $persona->id,
                            'tipo'      => $tipo_key,
                            'orden'     => $index + 1,
                        ]);
                    }
                }
            }

            // Registro de auditoría, en la misma transacción: se guardan los dos o ninguno
            $despues = $this->snapshotLista($lista->id);
            $resumen = $this->resumenCambios($antes, $despues);

            if ($esExcepcion || !empty($resumen)) {
                ListaAuditoria::create([
                    'id_lista'   => $lista->id,
                    'id_usuario' => auth()->id(),
                    'accion'     => $esExcepcion ? ListaAuditoria::EXCEPCION_TITULARES : ListaAuditoria::EDICION,
                    'motivo'     => $esExcepcion ? $motivo : null,
                    'resumen'    => $resumen,
                    'antes'      => $antes,
                    'despues'    => $despues,
                    'created_at' => now(),
                ]);
            }

            DB::commit();

            if ($esExcepcion) {
                // Además del registro en la base, queda en el log de la aplicación
                Log::warning('Lista guardada con titulares incompletos (excepción autorizada)', [
                    'id_lista'   => $lista->id,
                    'usuario'    => auth()->id(),
                    'titulares'  => $cantTitulares,
                    'requeridos' => $reglas['min_titulares'],
                    'motivo'     => $motivo,
                    'resumen'    => $resumen,
                ]);
            }

            return response()->json([
                'message'   => 'Lista actualizada correctamente',
                'excepcion' => $esExcepcion,
                'lista'     => $lista->fresh(['apoderado', 'postulantes.persona', 'facultad', 'claustro']),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al actualizar la lista',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    // Soft delete de una lista
    public function destroy(Request $request, $id): JsonResponse {
        $lista = Lista::find($id);

        if (!$lista) {
            return response()->json(['message' => 'Lista no encontrada'], 404);
        }

        $request->validate([
            'motivo_baja' => 'required|string|max:500',
        ]);

        $lista->motivo_baja  = $request->motivo_baja;
        $lista->eliminado_por = auth()->id();
        $lista->save();
        $lista->delete();

        return response()->json(['message' => 'Lista eliminada correctamente']);
    }

    // Listado de listas eliminadas (solo admin)
    public function indexEliminadas(Request $request): JsonResponse {
        $query = Lista::onlyTrashed()
            ->with(['apoderado', 'facultad', 'claustro', 'eliminadoPor'])
            ->orderByDesc('deleted_at');

        if ($request->filled('anio')) {
            $query->where('anio', (int) $request->anio);
        }

        return response()->json($query->get());
    }

    // Detalle de una lista eliminada
    public function showEliminada($id): JsonResponse {
        $lista = Lista::onlyTrashed()
            ->with([
                'apoderado',
                'postulantes' => fn($q) => $q->orderBy('tipo')->orderBy('orden'),
                'postulantes.persona',
                'facultad',
                'claustro',
                'avales',
                'avales.persona',
                'eliminadoPor',
            ])
            ->find($id);

        if (!$lista) {
            return response()->json(['message' => 'Lista eliminada no encontrada'], 404);
        }

        return response()->json($lista);
    }

    //Para numeración en modo historico
    public function numerosDisponibles(Request $request) {
        $request->validate([
            'anio' => ['required', 'integer'],
            'tipo' => ['required', 'in:superior,directivo,decano,rector'],
            'id_claustro' => ['nullable', 'integer'],
        ]);

        $anio = $request->anio;
        $tipo = $request->tipo;
        $idClaustro = $request->id_claustro;

        $query = Lista::where('anio', $anio)
            ->where('tipo', $tipo);

        if (in_array($tipo, ['superior', 'directivo'])) {
            $query->where('id_claustro', $idClaustro);
        }

        $utilizados = $query
            ->whereNotNull('numero')
            ->pluck('numero')
            ->map(fn ($numero) => (int) $numero)
            ->toArray();

        $disponibles = [];

        for ($numero =1; $numero <= 50; $numero++) {
            if (!in_array($numero, $utilizados, true)) {
                $disponibles[] = $numero;
            }
        }

        return response()->json([
            'disponibles' => $disponibles,
        ]);
    }

    // =====================================================
    // AUDITORÍA DE LISTAS
    // =====================================================

    // Última excepción de titulares incompletos autorizada para la lista (o null)
    private function ultimaExcepcion(int $idLista): ?array
    {
        $e = ListaAuditoria::with('usuario:id,name')
            ->where('id_lista', $idLista)
            ->where('accion', ListaAuditoria::EXCEPCION_TITULARES)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $e ? ['usuario' => $e->usuario?->name, 'fecha' => $e->created_at] : null;
    }

    // Foto de la lista (datos, apoderado y postulantes) para compararla antes/después
    private function snapshotLista(int $idLista): array
    {
        $l = Lista::with([
            'apoderado',
            'postulantes' => fn($q) => $q->orderBy('tipo')->orderBy('orden'),
            'postulantes.persona',
        ])->findOrFail($idLista);

        $postulantes = fn(string $tipo) => $l->postulantes
            ->where('tipo', $tipo)
            ->sortBy('orden')
            ->map(fn($p) => [
                'orden'      => $p->orden,
                'id_persona' => $p->id_persona,
                'dni'        => $p->persona->dni      ?? null,
                'apellido'   => $p->persona->apellido ?? null,
                'nombre'     => $p->persona->nombre   ?? null,
            ])
            ->values()
            ->all();

        return [
            'nombre'    => $l->nombre,
            'sigla'     => $l->sigla,
            'apoderado' => [
                'dni'      => $l->apoderado->dni      ?? null,
                'apellido' => $l->apoderado->apellido ?? null,
                'nombre'   => $l->apoderado->nombre   ?? null,
                'telefono' => $l->apoderado->telefono ?? null,
                'email'    => $l->apoderado->email    ?? null,
            ],
            'titulares' => $postulantes('titular'),
            'suplentes' => $postulantes('suplente'),
        ];
    }

    // Frases que describen qué cambió entre dos fotos de la lista
    private function resumenCambios(array $antes, array $despues): array
    {
        $cambios = [];

        foreach (['nombre' => 'Nombre', 'sigla' => 'Sigla'] as $campo => $etiqueta) {
            if (($antes[$campo] ?? null) !== ($despues[$campo] ?? null)) {
                $cambios[] = "{$etiqueta}: «" . ($antes[$campo] ?? '—') . '» → «' . ($despues[$campo] ?? '—') . '»';
            }
        }

        $camposApoderado = [
            'dni' => 'DNI', 'apellido' => 'apellido', 'nombre' => 'nombre',
            'telefono' => 'teléfono', 'email' => 'email',
        ];

        foreach ($camposApoderado as $campo => $etiqueta) {
            if (($antes['apoderado'][$campo] ?? null) !== ($despues['apoderado'][$campo] ?? null)) {
                $cambios[] = "Apoderado, {$etiqueta}: " . ($antes['apoderado'][$campo] ?? '—')
                           . ' → ' . ($despues['apoderado'][$campo] ?? '—');
            }
        }

        foreach (['titulares' => 'titular', 'suplentes' => 'suplente'] as $clave => $singular) {
            $a = collect($antes[$clave] ?? []);
            $d = collect($despues[$clave] ?? []);

            $idsAntes   = $a->pluck('id_persona')->all();
            $idsDespues = $d->pluck('id_persona')->all();

            if (count($idsAntes) !== count($idsDespues)) {
                $cambios[] = ucfirst($clave) . ': ' . count($idsAntes) . ' → ' . count($idsDespues);
            }

            $quitados  = array_values(array_diff($idsAntes, $idsDespues));
            $agregados = array_values(array_diff($idsDespues, $idsAntes));

            foreach ($a->whereIn('id_persona', $quitados) as $p) {
                $cambios[] = 'Se quitó a ' . $this->nombrePostulante($p) . " — {$singular} nº {$p['orden']}";
            }

            foreach ($d->whereIn('id_persona', $agregados) as $p) {
                $cambios[] = 'Se agregó a ' . $this->nombrePostulante($p) . " — {$singular} nº {$p['orden']}";
            }

            // Mismas personas, distinto orden entre las que se mantienen
            $restoAntes   = array_values(array_diff($idsAntes, $quitados));
            $restoDespues = array_values(array_diff($idsDespues, $agregados));

            if ($restoAntes !== $restoDespues) {
                $cambios[] = "Cambió el orden de los {$clave}";
            }
        }

        return $cambios;
    }

    private function nombrePostulante(array $p): string
    {
        return trim(($p['apellido'] ?? '') . ', ' . ($p['nombre'] ?? '')) . ' (DNI ' . ($p['dni'] ?? '—') . ')';
    }
}
