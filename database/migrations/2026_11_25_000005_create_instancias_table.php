<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instancias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('caso_id')->constrained('casos')->restrictOnDelete();
            $table->char('radicado', 23);
            $table->string('cpnu_id_proceso')->nullable()->unique();
            $table->string('cpnu_id_conexion')->nullable();
            $table->char('cod_despacho', 12)->nullable();
            $table->string('despacho_nombre')->nullable();
            $table->string('ciudad')->nullable();
            $table->string('departamento')->nullable();
            $table->string('ponente')->nullable();
            $table->string('tipo_proceso')->nullable();
            $table->string('clase_proceso')->nullable();
            $table->string('subclase_proceso')->nullable();
            $table->date('fecha_proceso')->nullable();
            $table->boolean('es_privado')->nullable();
            $table->string('estado_proceso')->nullable(); // activo|terminado|archivado|desconocido
            $table->string('estado_proceso_origen')->nullable();
            $table->string('fuente_ultima_actualizacion')->nullable();
            $table->timestamp('ultima_revision_at')->nullable();
            $table->date('ultima_actuacion_fecha')->nullable();
            $table->timestamps();

            $table->unique(['radicado', 'cod_despacho']);
            $table->index('caso_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instancias');
    }
};
