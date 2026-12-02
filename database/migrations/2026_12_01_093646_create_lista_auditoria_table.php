<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lista_auditoria', function (Blueprint $table) {
            $table->id();

            // Sin cascade: el registro nunca se pierde aunque la lista se elimine (soft delete)
            $table->foreignId('id_lista')->constrained('listas');
            $table->foreignId('id_usuario')->constrained('users');

            // 'edicion' | 'excepcion_titulares_incompletos'
            $table->string('accion', 60);
            $table->text('motivo')->nullable();

            $table->jsonb('resumen')->nullable();   // lista de frases con lo que cambió
            $table->jsonb('antes')->nullable();     // foto completa de la lista antes del cambio
            $table->jsonb('despues')->nullable();   // foto completa de la lista después del cambio

            $table->timestamp('created_at')->useCurrent();

            $table->index(['id_lista', 'created_at']);
        });

        // El registro es de solo agregado: ni la aplicación ni una consulta directa
        // pueden modificar o borrar filas (PostgreSQL).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lista_auditoria_inmutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'lista_auditoria es de solo agregado: no se pueden modificar ni borrar registros';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_lista_auditoria_inmutable
                BEFORE UPDATE OR DELETE ON lista_auditoria
                FOR EACH ROW EXECUTE PROCEDURE lista_auditoria_inmutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('lista_auditoria');
        DB::unprepared('DROP FUNCTION IF EXISTS lista_auditoria_inmutable()');
    }
};
