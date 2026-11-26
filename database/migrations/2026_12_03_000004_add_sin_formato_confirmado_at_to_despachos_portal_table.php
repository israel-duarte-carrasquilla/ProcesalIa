<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Última falla de formato que confirmó despachos_portal.sin_formato (Plan 2c). Sin una nueva en
 * 7 días, el juzgado deja de estar sin formato (DespachoPortal::sinFormatoVigente()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->dateTime('sin_formato_confirmado_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('despachos_portal', function (Blueprint $table) {
            $table->dropColumn('sin_formato_confirmado_at');
        });
    }
};
