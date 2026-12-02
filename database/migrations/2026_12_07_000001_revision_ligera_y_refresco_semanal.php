<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión ligera diaria (Plan 2c, Task 11):
 * - revisiones.modo: 'ligera' en las revisiones de CPNU de la confirmación diaria y de los lotes por
 *   radicado (una petición si nada cambió); null en las completas (prioritaria, carga inicial,
 *   manual). Con su duracion_ms se mide la capacidad de la confirmación.
 * - instancias.refresco_completo_at: último refresco semanal completo (detalle, sujetos y todas
 *   las actuaciones) de la instancia; repartido en la semana por id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('revisiones', function (Blueprint $table) {
            $table->string('modo', 10)->nullable();
            // ConfirmacionContinua::segundosPorCaso(): revisiones ligeras de las últimas 24 h.
            $table->index(['modo', 'inicio'], 'revisiones_modo_inicio_index');
        });
        Schema::table('instancias', function (Blueprint $table) {
            $table->dateTime('refresco_completo_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('revisiones', function (Blueprint $table) {
            $table->dropIndex('revisiones_modo_inicio_index');
            $table->dropColumn('modo');
        });
        Schema::table('instancias', function (Blueprint $table) {
            $table->dropColumn('refresco_completo_at');
        });
    }
};
