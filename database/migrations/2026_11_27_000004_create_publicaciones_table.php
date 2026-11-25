<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('publicaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('caso_id')->constrained('casos')->restrictOnDelete();
            $table->foreignId('instancia_id')->nullable()->constrained('instancias')->restrictOnDelete();
            $table->unsignedBigInteger('portal_file_entry_id')->unique();
            $table->string('titulo');
            $table->string('tipo'); // estado|providencia|otro
            $table->string('numero_estado')->nullable();
            $table->date('fecha_fijacion')->nullable();
            $table->timestamp('subida_at'); // UTC
            $table->string('subida_por')->nullable();
            $table->text('url_vista')->nullable();
            $table->text('url_pdf')->nullable();
            $table->text('extracto')->nullable();
            $table->string('asignacion'); // automatica|por_revisar
            $table->timestamp('vista_primera_vez_at')->nullable();
            $table->timestamps();

            $table->index(['instancia_id', 'subida_at']);
            $table->index('caso_id');
        });

        Schema::create('actuacion_publicacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actuacion_id')->constrained('actuaciones')->restrictOnDelete();
            $table->foreignId('publicacion_id')->constrained('publicaciones')->restrictOnDelete();
            $table->string('confianza'); // alta|por_revisar
            $table->timestamps();

            $table->unique(['actuacion_id', 'publicacion_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actuacion_publicacion');
        Schema::dropIfExists('publicaciones');
    }
};
