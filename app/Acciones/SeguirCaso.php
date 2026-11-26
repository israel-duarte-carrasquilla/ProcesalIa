<?php

namespace App\Acciones;

use App\Dominio\Despachos\CodigoDespacho;
use App\Dominio\Radicado;
use App\Enums\Rol;
use App\Jobs\CargaInicialCaso;
use App\Models\Caso;
use App\Models\Organizacion;
use App\Models\Seguimiento;
use App\Models\User;
use App\Support\Auditar;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class SeguirCaso
{
    /** @var list<int>|null casos para la carga inicial mientras se recogen (recogerCargasIniciales()) */
    private ?array $cargas = null;

    /**
     * Corre $trabajo (p. ej. una importación) sin anotar la carga inicial de cada caso: devuelve
     * los casos que la necesitan, para anotarlas juntas (CargaInicialCaso::solicitar, no manuales).
     *
     * @return list<int>
     */
    public function recogerCargasIniciales(callable $trabajo): array
    {
        $previas = $this->cargas;
        $this->cargas = [];
        try {
            $trabajo();

            return array_values(array_unique($this->cargas));
        } finally {
            $this->cargas = $previas;
        }
    }

    /**
     * Un caso sin historial (nuevo en la plataforma, o que ninguna organización siguió antes) anota
     * su carga inicial (Plan 2c, Task 10) después de confirmar la transacción, como registro manual
     * (corre aunque RECOLECCION_ACTIVA esté apagada).
     *
     * @param  list<int>  $asignarA
     * @param  ?string  $codDespachoConfirmado  juzgado actual confirmado por la persona (12 dígitos,
     *                                          ya validado contra el catálogo activo); null no cambia
     *                                          el que haya
     */
    public function ejecutar(Organizacion $org, User $por, Radicado $radicado, array $asignarA = [], ?string $alias = null, ?string $codDespachoConfirmado = null): Seguimiento
    {
        if ($codDespachoConfirmado !== null && ! CodigoDespacho::valido($codDespachoConfirmado)) {
            throw new InvalidArgumentException('El código del juzgado debe tener exactamente 12 dígitos.');
        }

        [$seguimiento, $sinHistorial] = DB::transaction(function () use ($org, $por, $radicado, $asignarA, $alias, $codDespachoConfirmado) {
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

            if ($codDespachoConfirmado !== null && $seguimiento->cod_despacho_confirmado !== $codDespachoConfirmado) {
                if (! $creado) {
                    $antes['cod_despacho_confirmado'] = $seguimiento->cod_despacho_confirmado;
                }
                $seguimiento->forceFill(['cod_despacho_confirmado' => $codDespachoConfirmado, 'despacho_confirmado_at' => now()])->save();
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
                'cod_despacho_confirmado' => $codDespachoConfirmado,
            ], $por);

            // Sin historial: ningún otro seguimiento del caso, de ninguna organización, ni terminado.
            $sinHistorial = $creado && ! Seguimiento::sinAislamiento()->where('caso_id', $caso->id)
                ->whereKeyNot($seguimiento->id)->exists();

            return [$seguimiento, $sinHistorial];
        });

        if ($sinHistorial) {
            if ($this->cargas !== null) {
                $this->cargas[] = (int) $seguimiento->caso_id;
            } else {
                CargaInicialCaso::solicitar([(int) $seguimiento->caso_id], manual: true);
            }
        }

        return $seguimiento;
    }
}
