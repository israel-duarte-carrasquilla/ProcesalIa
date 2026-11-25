<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidentes_fuente', function (Blueprint $table) {
            // Último estado HTTP visto durante el incidente (null: red/timeout/formato). 403/429 = posible bloqueo.
            $table->unsignedSmallInteger('ultimo_http_status')->nullable();
            // usuarios_avisados es el conteo del aviso de caída; este, el del restablecimiento.
            $table->unsignedInteger('usuarios_avisados_restablecimiento')->default(0);
            // El restablecimiento pendiente no se envió porque la fuente volvió a caer antes.
            $table->boolean('restablecimiento_omitido')->default(false);
        });

        Schema::table('estado_fuentes', function (Blueprint $table) {
            // Errores nuestros (no de la fuente) seguidos en la sonda; no abren incidentes.
            $table->unsignedInteger('errores_internos_consecutivos')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('estado_fuentes', function (Blueprint $table) {
            $table->dropColumn('errores_internos_consecutivos');
        });
        Schema::table('incidentes_fuente', function (Blueprint $table) {
            $table->dropColumn(['ultimo_http_status', 'usuarios_avisados_restablecimiento', 'restablecimiento_omitido']);
        });
    }
};
