<?php

namespace App\Acciones;

use App\Dominio\Radicado;
use App\Enums\Rol;
use App\Models\Caso;
use App\Models\Organizacion;
use App\Models\Seguimiento;
use App\Models\User;
use App\Support\Auditar;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use RuntimeException;

class SeguirCaso
{
    /**
     * @param  list<int>  $asignarA
     */
    public function ejecutar(Organizacion $org, User $por, Radicado $radicado, array $asignarA = [], ?string $alias = null): Seguimiento
    {
        return DB::transaction(function () use ($org, $por, $radicado, $asignarA, $alias) {
            if ($por->organizacion_id !== $org->id && $por->rol !== Rol::Superadmin) {
                throw new InvalidArgumentException('El usuario no pertenece a la organización.');
            }

            $ids = array_values(array_unique(array_map('intval', $asignarA)));
            if ($por->rol === Rol::Abogado && $por->organizacion_id === $org->id) {
                $ids[] = $por->id;
                $ids = array_values(array_unique($ids));
            }

            if ($ids !== []) {
                $validos = User::activos()->where('organizacion_id', $org->id)->whereIn('id', $ids)->count();
                if ($validos !== count($ids)) {
                    throw new InvalidArgumentException('Solo se puede asignar a usuarios activos de la misma organización.');
                }
            }

            try {
                $caso = Caso::firstOrCreate(['radicado_base' => $radicado->base()]);
            } catch (UniqueConstraintViolationException) {
                // Lectura actual (no la instantánea REPEATABLE READ) para ver la fila recién confirmada.
                $caso = Caso::where('radicado_base', $radicado->base())->lockForUpdate()->first()
                    ?? throw new RuntimeException('No se pudo registrar el caso; intente de nuevo.');
            }

            $buscar = fn () => Seguimiento::sinAislamiento()
                ->where('organizacion_id', $org->id)
                ->where('caso_id', $caso->id)
                ->lockForUpdate()
                ->first();
            $seguimiento = $buscar();

            $creado = $seguimiento === null;
            $antes = null;

            if ($creado) {
                $nuevo = new Seguimiento(['alias' => $alias]);
                $nuevo->forceFill([
                    'organizacion_id' => $org->id,
                    'caso_id' => $caso->id,
                    'activo_desde' => now(config('app.display_timezone'))->toDateString(),
                    'creado_por' => $por->id,
                ]);
                try {
                    $nuevo->save();
                    $seguimiento = $nuevo;
                } catch (UniqueConstraintViolationException) {
                    // Otra solicitud concurrente lo creó: tratarlo como existente.
                    $seguimiento = $buscar()
                        ?? throw new RuntimeException('No se pudo registrar el seguimiento; intente de nuevo.');
                    $creado = false;
                }
            }

            if (! $creado) {
                $antes = ['activo_hasta' => $seguimiento->activo_hasta?->toDateString()];
                if ($seguimiento->activo_hasta !== null) {
                    $seguimiento->forceFill(['activo_hasta' => null])->save();
                }
            }

            DB::table('seguimiento_radicados')->insertOrIgnore([
                'seguimiento_id' => $seguimiento->id,
                'radicado' => $radicado->completo(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($ids as $uid) {
                DB::table('asignaciones')->insertOrIgnore([
                    'seguimiento_id' => $seguimiento->id,
                    'user_id' => $uid,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            Auditar::registrar('caso.seguido', $seguimiento, $antes, [
                'radicado' => $radicado->completo(),
                'creado' => $creado,
                'asignados' => $ids,
            ], $por);

            return $seguimiento;
        });
    }
}
