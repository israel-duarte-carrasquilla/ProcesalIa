<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estado_fuentes', function (Blueprint $table) {
            $table->id();
            $table->string('fuente')->unique(); // cpnu|portal
            $table->unsignedInteger('fallos_consecutivos')->default(0);
            $table->unsignedInteger('exitos_consecutivos')->default(0);
            $table->timestamp('ultimo_ok_at')->nullable();
            $table->timestamp('ultimo_fallo_at')->nullable();
            $table->string('ultimo_error', 500)->nullable();
            $table->foreignId('incidente_abierto_id')->nullable()->constrained('incidentes_fuente')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estado_fuentes');
    }
};
