<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sujetos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('instancia_id')->constrained('instancias')->restrictOnDelete();
            $table->unsignedBigInteger('cpnu_id_reg_sujeto')->unique();
            $table->string('tipo_sujeto')->nullable();
            $table->string('nombre');
            $table->string('nombre_normalizado');
            $table->boolean('es_emplazado')->default(false);
            $table->string('identificacion_fuente')->nullable();
            $table->timestamps();

            $table->index('instancia_id');
            $table->index('nombre_normalizado');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sujetos');
    }
};
