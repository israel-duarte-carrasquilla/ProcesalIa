<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Código de 12 dígitos del juzgado en el directorio (Plan 2c, Task 8): las instancias se
 * vinculan a su juzgado por cod_despacho = codigo y, si no, por nombre. No es único: CPNU
 * escribe a veces el mismo juzgado con dos nombres (dos filas, el mismo código).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->char('codigo', 12)->nullable()->after('despacho_nombre');
            $table->index('codigo');
        });
    }

    public function down(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->dropIndex(['codigo']);
            $table->dropColumn('codigo');
        });
    }
};
