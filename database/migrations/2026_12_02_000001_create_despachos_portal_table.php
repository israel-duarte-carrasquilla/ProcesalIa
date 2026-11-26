<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Directorio de juzgados en el portal (Plan 2c): por cada nombre de despacho de CPNU, el
 * prefijo con que el portal titula sus estados ("<prefijo>_DD-MM-AAAA (n).pdf").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('despachos_portal', function (Blueprint $table) {
            $table->id();
            // Nombre de CPNU tal cual está en instancias.despacho_nombre.
            $table->string('despacho_nombre', 255)->unique();
            // Tal cual en el título (minúsculas, mismo espaciado y guiones): la búsqueda es exacta.
            $table->string('prefijo_portal', 255)->nullable();
            $table->string('origen', 20)->nullable(); // aprendido|manual
            $table->date('ultimo_estado_fecha')->nullable();
            $table->dateTime('ultimo_intento_at')->nullable();
            $table->boolean('sin_formato')->default(false);
            $table->dateTime('sin_formato_desde')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('despachos_portal');
    }
};
