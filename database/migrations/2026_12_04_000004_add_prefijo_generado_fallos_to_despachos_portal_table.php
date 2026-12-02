<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Intentos fallidos seguidos de procesalia:generar-prefijos por juzgado (Plan 2c, Task 8): tras
 * fuentes.catalogo.generar_prefijos_fallos_max se reintenta solo una vez por semana.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->unsignedSmallInteger('prefijo_generado_fallos')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->dropColumn('prefijo_generado_fallos');
        });
    }
};
