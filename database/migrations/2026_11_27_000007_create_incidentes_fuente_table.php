<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidentes_fuente', function (Blueprint $table) {
            $table->id();
            $table->string('fuente'); // cpnu|portal
            $table->timestamp('inicio_at');
            $table->timestamp('fin_at')->nullable(); // null mientras dure
            $table->unsignedInteger('duracion_segundos')->nullable();
            $table->string('ultimo_error', 500)->nullable();
            $table->timestamp('aviso_caida_enviado_at')->nullable();
            $table->timestamp('aviso_restablecimiento_enviado_at')->nullable();
            $table->unsignedInteger('usuarios_avisados')->default(0);
            $table->timestamps();

            $table->index(['fuente', 'fin_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidentes_fuente');
    }
};
