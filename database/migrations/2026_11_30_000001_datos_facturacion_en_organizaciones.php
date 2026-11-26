<?php

use App\Dominio\Identificacion\IdentificacionInvalida;
use App\Dominio\Identificacion\NumeroIdentificacion;
use App\Enums\TipoIdentificacion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Datos de facturación de la organización: nit pasa a numero_identificacion (con su tipo),
 * más nombre/razón social de facturación, datos opcionales y persona que recibe las facturas.
 *
 * Reanudable: en MariaDB/MySQL cada DDL se confirma sola, así que si un paso falla la migración
 * queda sin registrar con parte del esquema ya cambiado. Cada paso comprueba el estado antes de
 * actuar y los rellenos son idempotentes, en up() y en down().
 */
return new class extends Migration
{
    private const TABLA = 'organizaciones';

    private const LARGO_NUMERO = 30;

    /** Columnas nuevas (además del renombre) con su longitud, en orden. */
    private const NUEVAS = [
        'tipo_identificacion' => 10,
        'facturacion_nombre' => 255,
        'facturacion_direccion' => 255,
        'facturacion_ciudad' => 100,
        'facturacion_telefono' => 30,
        'contacto_facturacion_nombre' => 255,
        'contacto_facturacion_telefono' => 30,
        'contacto_facturacion_correo' => 255,
    ];

    public function up(): void
    {
        $columna = Schema::hasColumn(self::TABLA, 'nit') ? 'nit' : 'numero_identificacion';

        // 1. Sin DDL todavía: limpia espacios (también el duro), vacío => null, y comprueba el largo.
        $this->limpiarEspacios($columna);
        $largos = DB::table(self::TABLA)->whereNotNull($columna)->pluck($columna, 'id')
            ->filter(fn ($n) => mb_strlen((string) $n) > self::LARGO_NUMERO);
        if ($largos->isNotEmpty()) {
            throw new RuntimeException('Número de identificación de más de '.self::LARGO_NUMERO
                .' caracteres en organizaciones id: '.$largos->keys()->implode(', '));
        }

        // 2. Esquema, paso a paso y solo lo que falte.
        if ($columna === 'nit') {
            Schema::table(self::TABLA, fn (Blueprint $t) => $t->renameColumn('nit', 'numero_identificacion'));
        }
        Schema::table(self::TABLA, fn (Blueprint $t) => $t->string('numero_identificacion', self::LARGO_NUMERO)->nullable()->change());
        foreach (self::NUEVAS as $nueva => $largo) {
            if (! Schema::hasColumn(self::TABLA, $nueva)) {
                Schema::table(self::TABLA, fn (Blueprint $t) => $t->string($nueva, $largo)->nullable());
            }
        }

        // 3. Rellenos idempotentes: solo filas aún sin tipo / sin nombre de facturación.
        DB::table(self::TABLA)->whereNull('tipo_identificacion')->whereNotNull('numero_identificacion')
            ->orderBy('id')->get(['id', 'numero_identificacion'])
            ->each(function ($fila) {
                try {
                    $normalizado = NumeroIdentificacion::normalizar(TipoIdentificacion::NIT, $fila->numero_identificacion);
                } catch (IdentificacionInvalida) {
                    return; // Se deja el número tal cual y sin tipo: el índice pide revisarlo.
                }
                DB::table(self::TABLA)->where('id', $fila->id)
                    ->update(['numero_identificacion' => $normalizado, 'tipo_identificacion' => TipoIdentificacion::NIT->value]);
            });
        DB::table(self::TABLA)->whereNull('facturacion_nombre')->update(['facturacion_nombre' => DB::raw('nombre')]);
    }

    public function down(): void
    {
        $existentes = array_values(array_filter(array_keys(self::NUEVAS), fn ($c) => Schema::hasColumn(self::TABLA, $c)));
        if ($existentes !== []) {
            Schema::table(self::TABLA, fn (Blueprint $t) => $t->dropColumn($existentes));
        }

        if (Schema::hasColumn(self::TABLA, 'numero_identificacion') && ! Schema::hasColumn(self::TABLA, 'nit')) {
            Schema::table(self::TABLA, fn (Blueprint $t) => $t->renameColumn('numero_identificacion', 'nit'));
        }

        if (Schema::hasColumn(self::TABLA, 'nit')) {
            Schema::table(self::TABLA, fn (Blueprint $t) => $t->string('nit')->nullable()->change());
        }
    }

    private function limpiarEspacios(string $columna): void
    {
        DB::table(self::TABLA)->whereNotNull($columna)->orderBy('id')->get(['id', $columna])
            ->each(function ($fila) use ($columna) {
                $limpio = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $fila->{$columna}) ?? '';
                $limpio = $limpio === '' ? null : $limpio;
                if ($limpio !== $fila->{$columna}) {
                    DB::table(self::TABLA)->where('id', $fila->id)->update([$columna => $limpio]);
                }
            });
    }
};
