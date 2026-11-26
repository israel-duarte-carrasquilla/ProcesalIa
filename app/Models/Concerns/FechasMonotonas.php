<?php

namespace App\Models\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** Columnas de fecha y hora que solo avanzan: nunca se mueven hacia atrás (max()). */
trait FechasMonotonas
{
    /**
     * Guarda $cuando (en UTC) en $columna solo si está vacía o es anterior. Es un UPDATE
     * condicional en la base de datos, así que dos procesos concurrentes no se pisan. No toca
     * updated_at. Devuelve true si la fecha avanzó.
     */
    protected function adelantarFecha(string $columna, CarbonInterface $cuando): bool
    {
        $valor = Carbon::instance($cuando)->utc()->format('Y-m-d H:i:s');

        $avanzo = $this->newQueryWithoutScopes()
            ->whereKey($this->getKey())
            ->where(fn ($q) => $q->whereNull($columna)->orWhere($columna, '<', $valor))
            ->toBase()
            ->update([$columna => $valor]) > 0;

        if ($avanzo) {
            $this->setAttribute($columna, Carbon::parse($valor, 'UTC'));
            $this->syncOriginalAttribute($columna);
        }

        return $avanzo;
    }
}
