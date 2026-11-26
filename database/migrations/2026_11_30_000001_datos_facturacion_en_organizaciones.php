<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de facturación de la organización: nit pasa a numero_identificacion (con su tipo),
 * más nombre/razón social de facturación, datos opcionales y persona que recibe las facturas.
 */
return new class extends Migration
{
    private const OPCIONALES = [
        'facturacion_direccion' => 255,
        'facturacion_ciudad' => 100,
        'facturacion_telefono' => 30,
        'contacto_facturacion_nombre' => 255,
        'contacto_facturacion_telefono' => 30,
        'contacto_facturacion_correo' => 255,
    ];

    public function up(): void
    {
        // Antes de cualquier DDL (MariaDB no la revierte): ningún nit debe exceder la nueva longitud.
        $largos = DB::table('organizaciones')->whereNotNull('nit')->pluck('nit', 'id')
            ->filter(fn ($nit) => mb_strlen(trim((string) $nit)) > 30);
        if ($largos->isNotEmpty()) {
            throw new RuntimeException('NIT de más de 30 caracteres en organizaciones id: '.$largos->keys()->implode(', '));
        }

        Schema::table('organizaciones', function (Blueprint $table) {
            $table->renameColumn('nit', 'numero_identificacion');
        });

        Schema::table('organizaciones', function (Blueprint $table) {
            $table->string('numero_identificacion', 30)->nullable()->change();
            $table->string('tipo_identificacion', 10)->nullable()->after('numero_identificacion');
            $table->string('facturacion_nombre')->nullable()->after('tipo_identificacion');
            foreach (self::OPCIONALES as $columna => $largo) {
                $table->string($columna, $largo)->nullable();
            }
        });

        DB::table('organizaciones')->whereNotNull('numero_identificacion')
            ->update(['numero_identificacion' => DB::raw('TRIM(numero_identificacion)')]);
        DB::table('organizaciones')->where('numero_identificacion', '')->update(['numero_identificacion' => null]);
        DB::table('organizaciones')->whereNotNull('numero_identificacion')->update(['tipo_identificacion' => 'NIT']);
        DB::table('organizaciones')->update(['facturacion_nombre' => DB::raw('nombre')]);
    }

    public function down(): void
    {
        Schema::table('organizaciones', function (Blueprint $table) {
            $table->dropColumn(['tipo_identificacion', 'facturacion_nombre', ...array_keys(self::OPCIONALES)]);
        });

        Schema::table('organizaciones', function (Blueprint $table) {
            $table->renameColumn('numero_identificacion', 'nit');
        });

        Schema::table('organizaciones', function (Blueprint $table) {
            $table->string('nit')->nullable()->change();
        });
    }
};
