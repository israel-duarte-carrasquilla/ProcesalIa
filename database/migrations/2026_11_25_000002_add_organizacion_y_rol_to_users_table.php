<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // null solo para roles de plataforma
            $table->foreignId('organizacion_id')->nullable()->constrained('organizaciones')->restrictOnDelete();
            // nullable: el registro Breeze aún no asigna rol (se resuelve en el flujo de registro de organización)
            $table->string('rol')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organizacion_id');
            $table->dropColumn('rol');
        });
    }
};
