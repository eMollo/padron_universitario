<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Registro de auditoría de las listas: quién cambió qué, cuándo y (en las excepciones) por qué.
 * Es de solo agregado: no se actualiza ni se borra.
 */
class ListaAuditoria extends Model
{
    public const EDICION             = 'edicion';
    public const EXCEPCION_TITULARES = 'excepcion_titulares_incompletos';

    protected $table = 'lista_auditoria';

    public $timestamps = false;

    protected $fillable = [
        'id_lista', 'id_usuario', 'accion', 'motivo',
        'resumen', 'antes', 'despues', 'created_at',
    ];

    protected $casts = [
        'resumen'    => 'array',
        'antes'      => 'array',
        'despues'    => 'array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Devolver false cancela la operación
        static::updating(fn() => false);
        static::deleting(fn() => false);
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    public function lista()
    {
        return $this->belongsTo(Lista::class, 'id_lista');
    }
}