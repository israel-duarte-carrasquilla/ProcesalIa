<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bandeja de salida transaccional: el evento se guarda en la misma transacción que la fila
        // nueva y se despacha después de confirmar (y lo reintenta DespachadorNovedades).
        Schema::create('novedades_pendientes', function (Blueprint $table) {
            $table->id();
            $table->string('tipo');
            $table->json('payload');
            $table->dateTime('created_at')->nullable();
            $table->dateTime('despachada_at')->nullable();
            // Reclamo de un despachador; si muere sin marcar, otro la retoma pasado el plazo.
            $table->dateTime('reclamada_at')->nullable();
            $table->unsignedInteger('intentos')->default(0);
            $table->text('ultimo_error')->nullable();

            $table->index(['despachada_at', 'id']);
        });

        Schema::table('casos', function (Blueprint $table) {
            // Algún radicado seguido no tiene procesos en CPNU: se sigue solo por el portal.
            $table->boolean('solo_portal')->default(false);
            $table->dateTime('fijacion_recalculada_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('casos', function (Blueprint $table) {
            $table->dropColumn(['solo_portal', 'fijacion_recalculada_at']);
        });
        Schema::dropIfExists('novedades_pendientes');
    }
};
