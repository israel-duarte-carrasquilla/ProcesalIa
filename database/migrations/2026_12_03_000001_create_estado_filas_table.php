<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Filas de los estados leídos (Plan 2c, Task 3), solo de radicados de casos seguidos: nunca las
 * de casos ajenos (sus partes son datos personales). Una fila por (publicación, radicado, fecha
 * del auto, anotación); la anotación entra en la llave por su sha1 (anotacion_hash).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estado_filas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('publicacion_id')->constrained('publicaciones')->restrictOnDelete();
            $table->foreignId('caso_id')->constrained('casos')->restrictOnDelete();
            $table->foreignId('instancia_id')->nullable()->constrained('instancias')->restrictOnDelete();
            $table->char('radicado', 23);
            // Fecha del estado al que pertenece la fila (un PDF puede traer varios estados).
            $table->date('fecha_estado');
            $table->date('fecha_auto')->nullable();
            $table->text('anotacion');
            $table->char('anotacion_hash', 40);
            $table->string('asignacion', 20); // automatica|automatica_media|por_revisar
            $table->dateTime('confirmada_cpnu_at')->nullable();
            $table->timestamps();

            $table->unique(['publicacion_id', 'radicado', 'fecha_auto', 'anotacion_hash'], 'estado_filas_unica');
            $table->index('caso_id');
            $table->index('instancia_id');
            $table->index('asignacion');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estado_filas');
    }
};
