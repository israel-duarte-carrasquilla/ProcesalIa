<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('revisiones', function (Blueprint $table) {
            $table->id();
            $table->string('fuente'); // cpnu|portal
            $table->foreignId('caso_id')->constrained('casos')->restrictOnDelete();
            $table->timestamp('inicio');
            $table->unsignedInteger('duracion_ms')->nullable();
            $table->string('resultado'); // ok|error|sin_cambios
            $table->string('error_tipo')->nullable();
            $table->string('error_mensaje', 500)->nullable();
            $table->timestamps();

            $table->index(['caso_id', 'fuente', 'inicio']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revisiones');
    }
};
