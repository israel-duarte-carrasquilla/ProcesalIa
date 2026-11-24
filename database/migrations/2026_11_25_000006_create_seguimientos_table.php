<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seguimientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizacion_id')->constrained('organizaciones')->restrictOnDelete();
            $table->foreignId('caso_id')->constrained('casos')->restrictOnDelete();
            $table->string('alias')->nullable();
            $table->date('activo_desde');
            $table->date('activo_hasta')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organizacion_id', 'caso_id']);
        });

        Schema::create('seguimiento_radicados', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seguimiento_id')->constrained('seguimientos')->cascadeOnDelete();
            $table->char('radicado', 23);
            $table->timestamps();

            $table->unique(['seguimiento_id', 'radicado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seguimiento_radicados');
        Schema::dropIfExists('seguimientos');
    }
};
