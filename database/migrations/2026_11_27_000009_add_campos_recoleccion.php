<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campos que necesita la reconciliación (Plan 2, tarea 6):
 * - actuaciones: resultado completo de la regla de fijación (ambigua, término real, número de estado).
 * - instancias: cuándo se refrescaron por última vez Detalle y Sujetos (una vez al día).
 * - publicaciones.subida_at nullable: el portal a veces no trae la hora y no se inventa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('actuaciones', function (Blueprint $table) {
            $table->boolean('fecha_fijacion_ambigua')->default(false);
            $table->date('termino_inicio')->nullable();
            $table->date('termino_fin')->nullable();
            $table->string('numero_estado')->nullable();
        });

        Schema::table('instancias', function (Blueprint $table) {
            $table->dateTime('detalle_revisado_at')->nullable();
        });

        Schema::table('publicaciones', function (Blueprint $table) {
            $table->dateTime('subida_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('publicaciones', function (Blueprint $table) {
            $table->dateTime('subida_at')->nullable(false)->change();
        });

        Schema::table('instancias', function (Blueprint $table) {
            $table->dropColumn('detalle_revisado_at');
        });

        Schema::table('actuaciones', function (Blueprint $table) {
            $table->dropColumn(['fecha_fijacion_ambigua', 'termino_inicio', 'termino_fin', 'numero_estado']);
        });
    }
};
