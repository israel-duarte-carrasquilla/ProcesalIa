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
            // Hechos del PDF, globales: un mismo estado puede listar varios casos (ver caso_publicacion).
            $table->unsignedBigInteger('portal_file_entry_id')->unique();
            $table->string('titulo');
            $table->string('tipo'); // estado|providencia|otro
            $table->string('numero_estado')->nullable();
            $table->date('fecha_fijacion')->nullable();
            $table->dateTime('subida_at')->nullable(); // UTC; null si el portal no trae la hora
            $table->string('subida_por')->nullable();
            $table->text('url_vista')->nullable();
            $table->text('url_pdf')->nullable();
            $table->unsignedTinyInteger('url_pdf_intentos')->default(0);
            $table->dateTime('url_pdf_intentado_at')->nullable();
            $table->text('extracto')->nullable();
            $table->dateTime('vista_primera_vez_at')->nullable();
            $table->timestamps();

            $table->index('subida_at');
        });

        Schema::create('caso_publicacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('publicacion_id')->constrained('publicaciones')->restrictOnDelete();
            $table->foreignId('caso_id')->constrained('casos')->restrictOnDelete();
            $table->foreignId('instancia_id')->nullable()->constrained('instancias')->restrictOnDelete();
            $table->string('asignacion'); // automatica|por_revisar
            $table->timestamps();

            $table->unique(['publicacion_id', 'caso_id']);
            $table->index('instancia_id');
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
        Schema::dropIfExists('caso_publicacion');
        Schema::dropIfExists('publicaciones');
    }
};
