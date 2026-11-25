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
        });
    }

    public function down(): void
    {
        Schema::table('instancias', function (Blueprint $table) {
            $table->dropColumn('solo_portal');
        });
    }
};
