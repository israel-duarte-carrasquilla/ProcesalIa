<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de despachos judiciales (Plan 2c, Task 8): código de 12 dígitos y nombre, con sus
 * partes (CodigoDespacho) y los nombres de departamento, municipio, entidad y especialidad.
 * Fuentes: portada pública del portal, archivo del dueño (CSV) y CPNU. Dato público compartido
 * (sin organizacion_id). Nunca se borra: lo que deja de aparecer en el portal queda activo=false.
 * No guarda jueces, direcciones, teléfonos ni correos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogo_despachos', function (Blueprint $table) {
            $table->id();
            $table->char('codigo', 12)->unique();
            $table->string('nombre', 255);
            $table->char('departamento_codigo', 2);
            $table->string('departamento', 120)->nullable();
            $table->char('municipio_codigo', 3);
            $table->string('municipio', 120)->nullable();
            $table->char('entidad_codigo', 2);
            $table->string('entidad', 120)->nullable();
            $table->char('especialidad_codigo', 2);
            $table->string('especialidad', 120)->nullable();
            $table->char('numero', 3);
            $table->string('distrito', 120)->nullable();
            $table->string('circuito', 120)->nullable();
            $table->string('fuente', 20); // portal|archivo|cpnu
            $table->dateTime('visto_at')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();
            // Listas en cascada: departamento → municipio → entidad → especialidad → despacho.
            $table->index(['departamento_codigo', 'municipio_codigo', 'entidad_codigo', 'especialidad_codigo'], 'catalogo_despachos_cascada');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogo_despachos');
    }
};
