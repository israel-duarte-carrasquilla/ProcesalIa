<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('solicitudes_contacto', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('empresa');
            $table->string('correo');
            $table->string('telefono', 30)->nullable();
            $table->unsignedInteger('casos_aproximados')->nullable();
            $table->text('mensaje')->nullable();
            $table->string('ip', 45)->nullable();
            $table->boolean('correo_enviado')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_contacto');
    }
};
