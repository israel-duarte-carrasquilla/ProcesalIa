<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Origen del vínculo actuación ↔ publicación (Plan 2c). null = lo calcula la regla de fijación
 * (vinculador o documento de CPNU) y el recálculo lo puede quitar; 'estado_fila' = lo dejó
 * ResolverFilaEstado al confirmar con CPNU una fila de un estado leído (estado_fila_id): da la
 * fijación cierta (origen estado_pdf) con la fecha de esa fila y el recálculo lo conserva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('actuacion_publicacion', function (Blueprint $table) {
            $table->string('origen', 20)->nullable();
            $table->foreignId('estado_fila_id')->nullable()->constrained('estado_filas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('actuacion_publicacion', function (Blueprint $table) {
            $table->dropForeign(['estado_fila_id']);
            $table->dropColumn(['origen', 'estado_fila_id']);
        });
    }
};
