<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión ligera diaria (Plan 2c, Task 11):
 * - revisiones.modo: 'ligera' en las revisiones de CPNU de la confirmación diaria y de los lotes por
 *   radicado (una petición si nada cambió); null en las completas (prioritaria, carga inicial,
 *   manual). Con su duracion_ms se mide la capacidad de la confirmación.
 * - instancias.refresco_completo_at: último refresco semanal completo (detalle, sujetos y todas
 *   las actuaciones) de la instancia; repartido en la semana por id. Se siembra para las existentes
 *   (sembrarRefresco()).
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
        $this->sembrarRefresco();
    }

    /**
     * Instancias existentes: refresco_completo_at = la última vez que pasó su día (id módulo 7, día de
     * Bogotá), entre 1 y 7 días atrás. Así ninguna está vencida el día del despliegue (la puesta al día
     * de RefrescoSemanal refrescaría toda la cartera) y a cada una le toca su propio día. No se usa
     * now() para todas: todas tocarían el mismo día una semana después.
     */
    private function sembrarRefresco(): void
    {
        $hoy = (int) now((string) config('app.display_timezone', 'America/Bogota'))->dayOfWeek;
        for ($dia = 0; $dia < 7; $dia++) {
            $hace = ($hoy - $dia + 7) % 7 ?: 7;
            DB::table('instancias')->whereNull('refresco_completo_at')->whereRaw('id % 7 = ?', [$dia])
                ->update(['refresco_completo_at' => now()->subDays($hace)]);
        }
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
