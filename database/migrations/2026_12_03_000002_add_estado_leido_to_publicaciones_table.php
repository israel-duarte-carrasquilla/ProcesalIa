<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estado leído de su PDF (Plan 2c, Task 3):
 * - estado_incompleto: las filas leídas no cuadran con "Número de Registros" (se usa igual).
 * - estado_leido_at: cuándo se leyó el PDF. Marca el estado como ya procesado (no se vuelve a
 *   descargar) y su fecha_fijacion como cierta (origen estado_pdf). Una publicación creada por la
 *   búsqueda por radicado existe pero no está leída: la corrida de estados la lee igual.
 * - lectura_fallida_at: el PDF no se pudo leer como estado de Justicia XXI (juzgado sin_formato).
 *   Ese mismo archivo no se vuelve a descargar; solo se prueban los estados nuevos del juzgado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publicaciones', function (Blueprint $table) {
            $table->boolean('estado_incompleto')->default(false);
            $table->dateTime('estado_leido_at')->nullable();
            $table->dateTime('lectura_fallida_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('publicaciones', function (Blueprint $table) {
            $table->dropColumn(['estado_incompleto', 'estado_leido_at', 'lectura_fallida_at']);
        });
    }
};
