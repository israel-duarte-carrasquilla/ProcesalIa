<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan 2c, Task 10 (historial completo al registrar un caso):
 * - publicaciones.estado_texto: texto del PDF de un estado leído, comprimido con gzdeflate (binario,
 *   MEDIUMBLOB en MySQL/MariaDB), para sacar de él las filas de un caso nuevo sin volver a
 *   descargarlo. Null si no se guardó (ESTADO_TEXTO_GUARDAR apagado, texto por encima del tope o
 *   purgado a los ESTADO_TEXTO_DIAS días).
 * - publicaciones.estado_lectura_parcial: el estado se leyó por la carga inicial de UN caso y solo
 *   se guardaron sus filas; la corrida de estados lo vuelve a procesar (con el texto guardado).
 * - caso_publicacion.radicado_busqueda: radicado completo con el que la búsqueda por radicado
 *   trajo la publicación (regla del radicado exacto).
 * - caso_publicacion.asignacion_regla: de dónde salió la instancia asignada (radicado_exacto,
 *   estado_pdf, cpnu, manual, nombre); null sin instancia o en filas de antes.
 * - cargas_iniciales: turno de la carga inicial (un caso a la vez), con su fase y cursor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // BLOB tiene tope de 64 KB; el texto comprimido de un estado grande puede pasarlo. Un solo
            // ADD (sin ADD + MODIFY, que reconstruiría la tabla dos veces).
            DB::statement('ALTER TABLE publicaciones ADD estado_texto MEDIUMBLOB NULL');
        } else {
            Schema::table('publicaciones', function (Blueprint $table) {
                $table->binary('estado_texto')->nullable();
            });
        }
        Schema::table('publicaciones', function (Blueprint $table) {
            $table->boolean('estado_lectura_parcial')->default(false);
        });
        Schema::table('caso_publicacion', function (Blueprint $table) {
            $table->char('radicado_busqueda', 23)->nullable();
            $table->string('asignacion_regla', 20)->nullable();
        });
        Schema::create('cargas_iniciales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('caso_id')->unique()->constrained('casos')->cascadeOnDelete();
            // Registro uno a uno (formulario): va antes y corre aunque RECOLECCION_ACTIVA esté apagada.
            $table->boolean('manual')->default(false);
            $table->string('estado', 12)->default('pendiente'); // pendiente|en_curso|hecha
            $table->string('fase', 10)->default('completa');
            $table->unsignedBigInteger('despues_de')->default(0);
            $table->dateTime('origen_at')->nullable();
            // Último latido del trabajo en curso (o hasta cuándo espera su continuación).
            $table->dateTime('en_curso_at')->nullable();
            // Ficha del trabajo que tiene el turno: uno viejo (otra ficha) termina sin trabajar.
            $table->string('corrida_id', 32)->nullable();
            $table->dateTime('terminada_at')->nullable();
            $table->timestamps();

            $table->index(['estado', 'manual', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cargas_iniciales');
        Schema::table('caso_publicacion', function (Blueprint $table) {
            $table->dropColumn(['radicado_busqueda', 'asignacion_regla']);
        });
        Schema::table('publicaciones', function (Blueprint $table) {
            $table->dropColumn(['estado_texto', 'estado_lectura_parcial']);
        });
    }
};
