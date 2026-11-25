<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('invitacion_aceptada_at')->nullable();
        });

        // Los usuarios anteriores ya tenían contraseña propia: no deben aparecer como "pendientes".
        DB::table('users')->update(['invitacion_aceptada_at' => DB::raw('created_at')]);
        DB::table('users')->whereNull('invitacion_aceptada_at')->update(['invitacion_aceptada_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('invitacion_aceptada_at');
        });
    }
};
