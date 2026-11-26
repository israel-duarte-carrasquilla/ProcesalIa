<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Juzgado actual confirmado por la persona al registrar el caso (Plan 2c, Task 9): código de 12
 * dígitos del catálogo (catalogo_despachos) y cuándo se confirmó. Opcional: sin confirmación el
 * caso se sigue igual y CPNU dirá el juzgado. El recolector lo usa para desempatar la asignación
 * de publicaciones y filas de estado y para vincular el caso al directorio antes de CPNU.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seguimientos', function (Blueprint $table) {
            $table->char('cod_despacho_confirmado', 12)->nullable();
            $table->dateTime('despacho_confirmado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seguimientos', function (Blueprint $table) {
            $table->dropColumn(['cod_despacho_confirmado', 'despacho_confirmado_at']);
        });
    }
};
