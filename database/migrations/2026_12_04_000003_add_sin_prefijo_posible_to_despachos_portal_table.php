<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Juzgados cuyo prefijo no se puede hallar (Plan 2c, Task 8): titulan sus estados sin su nombre
 * ("ESTADO 168 DE NOVIEMBRE 18 DEL 2026 (1).pdf"). Sus casos van por radicado en cada corrida.
 * prefijo_generado_intento_at: último intento de procesalia:generar-prefijos (rota los juzgados).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->boolean('sin_prefijo_posible')->default(false);
            $table->string('sin_prefijo_motivo', 40)->nullable(); // titulos_sin_nombre
            $table->dateTime('sin_prefijo_posible_at')->nullable();
            $table->dateTime('prefijo_generado_intento_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->dropColumn(['sin_prefijo_posible', 'sin_prefijo_motivo', 'sin_prefijo_posible_at', 'prefijo_generado_intento_at']);
        });
    }
};
