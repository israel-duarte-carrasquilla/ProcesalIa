<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instancias', function (Blueprint $table) {
            // Proceso privado en CPNU: cod_despacho son los 12 primeros dígitos del radicado (juzgado
            // de radicación), no el codDespachoCompleto del Detalle. Se corrige si llega un Detalle.
            $table->boolean('cod_despacho_provisional')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('instancias', function (Blueprint $table) {
            $table->dropColumn('cod_despacho_provisional');
        });
    }
};
