<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Juzgado en el portal: prefijo de los títulos de sus estados, por nombre de despacho de CPNU.
 * Dato público compartido (sin organizacion_id). origen: aprendido|manual (manual no se pisa).
 */
class DespachoPortal extends Model
{
    public const APRENDIDO = 'aprendido';

    public const MANUAL = 'manual';

    protected $table = 'despachos_portal';

    protected $fillable = [
        'despacho_nombre',
        'prefijo_portal',
        'prefijos_alternos',
        'origen',
        'ultimo_estado_fecha',
        'ultimo_intento_at',
        'sin_formato',
        'sin_formato_desde',
        'sin_formato_confirmado_at',
    ];

    /** Forma con que se guarda y se busca despacho_nombre: sin espacios al borde y colapsados. */
    public static function normalizarNombre(?string $nombre): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $nombre));
    }

    /** Días que dura sin_formato sin una nueva falla de formato que lo confirme. */
    public const SIN_FORMATO_DIAS = 7;

    /**
     * sin_formato y confirmado (por la última falla de formato, o desde que se marcó) en los
     * últimos SIN_FORMATO_DIAS días. Vencido, el juzgado vuelve a tratarse como con formato.
     */
    public function sinFormatoVigente(): bool
    {
        $ultima = $this->sin_formato_confirmado_at ?? $this->sin_formato_desde;

        return (bool) $this->sin_formato && ($ultima === null || $ultima->gt(now()->subDays(self::SIN_FORMATO_DIAS)));
    }

    protected function casts(): array
    {
        return [
            'prefijos_alternos' => 'array',
            'ultimo_estado_fecha' => 'date',
            'ultimo_intento_at' => 'datetime',
            'sin_formato' => 'boolean',
            'sin_formato_desde' => 'datetime',
            'sin_formato_confirmado_at' => 'datetime',
        ];
    }
}
