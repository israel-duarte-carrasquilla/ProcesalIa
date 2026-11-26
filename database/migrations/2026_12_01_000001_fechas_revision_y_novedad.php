<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fechas de última revisión y de última novedad del caso, y del último aviso de una novedad
 * a cada organización (seguimientos.ultima_novedad_reportada_at; queda null hasta el Plan 4).
 *
 * - casos.ultima_revision_cpnu_at / ultima_revision_portal_at: max(revisiones.inicio) con
 *   resultado ok|sin_cambios de esa fuente; ultima_revision_at: lo mismo para cpnu y portal
 *   (la revisión 'fijacion' no consulta ninguna fuente).
 * - casos.ultima_novedad_at: max(created_at) de actuaciones, caso_publicacion e instancias.
 *
 * Reanudable e idempotente: cada columna se agrega solo si falta y los rellenos son UPDATE con
 * subconsulta correlacionada (MySQL/MariaDB y SQLite) que nunca mueven una fecha hacia atrás.
 */
return new class extends Migration
{
    private const CASOS = ['ultima_revision_at', 'ultima_revision_cpnu_at', 'ultima_revision_portal_at', 'ultima_novedad_at'];

    public function up(): void
    {
        foreach (self::CASOS as $columna) {
            if (! Schema::hasColumn('casos', $columna)) {
                Schema::table('casos', fn (Blueprint $t) => $t->dateTime($columna)->nullable());
            }
        }
        if (! Schema::hasColumn('seguimientos', 'ultima_novedad_reportada_at')) {
            Schema::table('seguimientos', fn (Blueprint $t) => $t->dateTime('ultima_novedad_reportada_at')->nullable());
        }

        $exitosas = "FROM revisiones r WHERE r.caso_id = casos.id AND r.resultado IN ('ok', 'sin_cambios')";
        $this->adelantar('ultima_revision_cpnu_at', "SELECT MAX(r.inicio) {$exitosas} AND r.fuente = 'cpnu'");
        $this->adelantar('ultima_revision_portal_at', "SELECT MAX(r.inicio) {$exitosas} AND r.fuente = 'portal'");
        $this->adelantar('ultima_revision_at', "SELECT MAX(r.inicio) {$exitosas} AND r.fuente IN ('cpnu', 'portal')");

        $this->adelantar('ultima_novedad_at', 'SELECT MAX(i.created_at) FROM instancias i WHERE i.caso_id = casos.id');
        $this->adelantar('ultima_novedad_at', 'SELECT MAX(a.created_at) FROM actuaciones a JOIN instancias i ON i.id = a.instancia_id WHERE i.caso_id = casos.id');
        $this->adelantar('ultima_novedad_at', 'SELECT MAX(cp.created_at) FROM caso_publicacion cp WHERE cp.caso_id = casos.id');
    }

    public function down(): void
    {
        if (Schema::hasColumn('seguimientos', 'ultima_novedad_reportada_at')) {
            Schema::table('seguimientos', fn (Blueprint $t) => $t->dropColumn('ultima_novedad_reportada_at'));
        }
        foreach (array_reverse(self::CASOS) as $columna) {
            if (Schema::hasColumn('casos', $columna)) {
                Schema::table('casos', fn (Blueprint $t) => $t->dropColumn($columna));
            }
        }
    }

    /** casos.$columna = ($subconsulta) solo donde esta es más nueva (o la columna está vacía). */
    private function adelantar(string $columna, string $subconsulta): void
    {
        DB::update("UPDATE casos SET {$columna} = ({$subconsulta})
            WHERE ({$subconsulta}) IS NOT NULL AND ({$columna} IS NULL OR {$columna} < ({$subconsulta}))");
    }
};
