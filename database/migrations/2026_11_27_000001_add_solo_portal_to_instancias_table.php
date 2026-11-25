<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instancias', function (Blueprint $table) {
            $table->boolean('solo_portal')->default(false);
            // Última vez que se refrescaron Detalle y Sujetos de CPNU (una vez al día).
            $table->dateTime('detalle_revisado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('instancias', function (Blueprint $table) {
            $table->dropColumn(['solo_portal', 'detalle_revisado_at']);
        });
    }
};
