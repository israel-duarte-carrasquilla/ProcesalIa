<?php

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
                $normalizado = $this->nitConDvValido((string) $fila->numero_identificacion);
                if ($normalizado === null) {
                    return; // Se deja el número tal cual y sin tipo: el índice pide revisarlo.
                }
                DB::table(self::TABLA)->where('id', $fila->id)
                    ->update(['numero_identificacion' => $normalizado, 'tipo_identificacion' => 'NIT']);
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

    /**
     * Copia congelada de la regla de NIT vigente al escribir esta migración (no se usa la clase de
     * dominio para que cambios futuros no alteren lo que hace la migración sobre datos reales).
     * Solo acepta NIT escrito con guion y DV correcto (DIAN); devuelve "base-DV" o null.
     */
    private function nitConDvValido(string $numero): ?string
    {
        $numero = preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', '', $numero) ?? '';
        if (preg_match('/^(\d+|\d{1,3}(?:\.\d{3})+)-(\d)$/', $numero, $m) !== 1) {
            return null;
        }
        $base = str_replace('.', '', $m[1]);
        if (preg_match('/^\d{8,10}$/', $base) !== 1 || preg_match('/^0+$/', $base) === 1) {
            return null;
        }

        $pesos = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43];
        $suma = 0;
        foreach (array_reverse(str_split($base)) as $i => $d) {
            $suma += (int) $d * $pesos[$i];
        }
        $residuo = $suma % 11;
        $dv = $residuo > 1 ? 11 - $residuo : $residuo;

        return (int) $m[2] === $dv ? $base.'-'.$m[2] : null;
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
