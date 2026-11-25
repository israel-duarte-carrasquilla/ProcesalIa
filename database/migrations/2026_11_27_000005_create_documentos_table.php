<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actuacion_id')->constrained('actuaciones')->restrictOnDelete();
            $table->unsignedBigInteger('cpnu_id_reg_documento')->unique();
            $table->string('nombre');
            $table->string('descripcion')->nullable();
            $table->string('tipo')->nullable();
            $table->timestamp('fecha_carga')->nullable();
            $table->text('url_descarga')->nullable();
            $table->timestamps();

            $table->index('actuacion_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos');
    }
};
