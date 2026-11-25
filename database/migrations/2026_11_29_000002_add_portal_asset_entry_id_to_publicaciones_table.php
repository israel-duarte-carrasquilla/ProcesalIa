<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Artículo de contenido web" del portal: no tiene fileEntryId sino assetEntryId (type=content).
 * Cada publicación tiene exactamente una de las dos identidades (ResultadoPortal::clave()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publicaciones', function (Blueprint $table) {
            // Conserva su índice único (change() no toca los índices).
            $table->unsignedBigInteger('portal_file_entry_id')->nullable()->change();
            $table->unsignedBigInteger('portal_asset_entry_id')->nullable()->unique()->after('portal_file_entry_id');
        });
    }

    public function down(): void
    {
        // Los contenidos web no caben en el esquema anterior (portal_file_entry_id obligatorio):
        // se eliminan con sus vínculos antes de volver a exigir la columna.
        $ids = DB::table('publicaciones')->whereNull('portal_file_entry_id')->pluck('id');
        $borradas = array_flip($ids->map(fn ($id) => (int) $id)->all());
        if ($borradas !== []) {
            // Novedades aún sin despachar que apuntan a esas publicaciones.
            DB::table('novedades_pendientes')->whereNull('despachada_at')->where('tipo', 'App\\Events\\PublicacionNueva')
                ->get(['id', 'payload'])
                ->filter(fn ($n) => isset($borradas[(int) (json_decode((string) $n->payload, true)['publicacionId'] ?? 0)]))
                ->pluck('id')->chunk(500)
                ->each(fn ($lote) => DB::table('novedades_pendientes')->whereIn('id', $lote)->delete());
        }
        foreach ($ids->chunk(500) as $lote) {
            DB::table('actuacion_publicacion')->whereIn('publicacion_id', $lote)->delete();
            DB::table('caso_publicacion')->whereIn('publicacion_id', $lote)->delete();
            DB::table('publicaciones')->whereIn('id', $lote)->delete();
        }

        Schema::table('publicaciones', function (Blueprint $table) {
            $table->dropUnique(['portal_asset_entry_id']);
            $table->dropColumn('portal_asset_entry_id');
        });
        Schema::table('publicaciones', function (Blueprint $table) {
            $table->unsignedBigInteger('portal_file_entry_id')->nullable(false)->change();
        });
    }
};
