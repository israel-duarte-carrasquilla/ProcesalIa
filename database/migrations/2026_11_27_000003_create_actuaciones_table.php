<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('actuaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instancia_id')->constrained('instancias')->restrictOnDelete();
            $table->unsignedBigInteger('cpnu_id_reg_actuacion')->unique();
            $table->bigInteger('cons_actuacion')->nullable();
            $table->date('fecha_actuacion')->nullable();
            $table->string('nombre');
            $table->text('anotacion')->nullable();
            $table->date('fecha_inicial')->nullable();
            $table->date('fecha_final')->nullable();
            $table->date('fecha_registro')->nullable();
            $table->boolean('con_documentos')->default(false);
            $table->boolean('es_fijacion_estado')->default(false);
            $table->date('fecha_fijacion')->nullable();
            $table->string('fecha_fijacion_origen')->nullable(); // cpnu_fijacion|portal_estado|por_confirmar|propia
            $table->boolean('fecha_fijacion_ambigua')->default(false);
            $table->date('termino_inicio')->nullable();
            $table->date('termino_fin')->nullable();
            $table->string('numero_estado')->nullable();
            // Reintento de documentos de CPNU (con_documentos sin filas en documentos).
            $table->dateTime('documentos_revisados_at')->nullable();
            $table->unsignedTinyInteger('documentos_intentos')->default(0);
            $table->dateTime('vista_primera_vez_at')->nullable();
            $table->dateTime('actualizada_at')->nullable();
            $table->timestamps();

            $table->index(['instancia_id', 'fecha_fijacion']);
            $table->index(['instancia_id', 'fecha_registro']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actuaciones');
    }
};
