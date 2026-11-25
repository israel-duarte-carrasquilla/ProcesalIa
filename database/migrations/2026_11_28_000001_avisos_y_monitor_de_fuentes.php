<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidentes_fuente', function (Blueprint $table) {
            // Estado de los avisos guardado en el incidente (null = aún no se ha enviado).
            $table->renameColumn('aviso_caida_enviado_at', 'aviso_caida_at');
            $table->renameColumn('aviso_restablecimiento_enviado_at', 'aviso_restablecimiento_at');
        });
        Schema::table('incidentes_fuente', function (Blueprint $table) {
            // La franja del panel busca los incidentes abiertos (fin_at null).
            $table->index('fin_at');
        });

        Schema::table('estado_fuentes', function (Blueprint $table) {
            // Primer fallo de la racha actual: inicio del incidente si se confirma la caída.
            $table->dateTime('primer_fallo_at')->nullable();
            // Primer éxito de la racha actual: fin del incidente si se confirma el restablecimiento.
            $table->dateTime('primer_exito_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('estado_fuentes', function (Blueprint $table) {
            $table->dropColumn(['primer_fallo_at', 'primer_exito_at']);
        });
        Schema::table('incidentes_fuente', function (Blueprint $table) {
            $table->dropIndex(['fin_at']);
        });
        Schema::table('incidentes_fuente', function (Blueprint $table) {
            $table->renameColumn('aviso_caida_at', 'aviso_caida_enviado_at');
            $table->renameColumn('aviso_restablecimiento_at', 'aviso_restablecimiento_enviado_at');
        });
    }
};
