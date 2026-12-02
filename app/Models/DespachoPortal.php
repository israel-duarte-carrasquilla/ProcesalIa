<?php

namespace App\Models;

use App\Dominio\Calendario\CalendarioHabil;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Juzgado en el portal: prefijo de los títulos de sus estados, por nombre de despacho de CPNU.
 * Dato público compartido (sin organizacion_id). origen: aprendido|generado|manual (manual no se
 * pisa; generado = candidato del catálogo confirmado con la búsqueda exacta). codigo: código de 12
 * dígitos del juzgado, si se conoce (las instancias se vinculan por él y, si no, por nombre).
 */
class DespachoPortal extends Model
{
    public const APRENDIDO = 'aprendido';

    public const MANUAL = 'manual';

    public const GENERADO = 'generado';

    protected $table = 'despachos_portal';

    protected $fillable = [
        'despacho_nombre',
        'codigo',
        'prefijo_portal',
        'prefijos_alternos',
        'origen',
        'ultimo_estado_fecha',
        'ultimo_intento_at',
        'sin_formato',
        'sin_formato_desde',
        'sin_formato_confirmado_at',
        'sin_prefijo_posible',
        'sin_prefijo_motivo',
        'sin_prefijo_posible_at',
        'prefijo_generado_intento_at',
        'prefijo_generado_fallos',
    ];

    /** sin_prefijo_motivo: el juzgado titula sus estados sin su nombre ("ESTADO 168 DE NOVIEMBRE ..."). */
    public const TITULOS_SIN_NOMBRE = 'titulos_sin_nombre';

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

    /** Días hábiles sin estado leído tras los que el prefijo se considera vencido (viejo). */
    public const DIAS_PREFIJO_VENCIDO = 3;

    /** Fecha (Y-m-d) DIAS_PREFIJO_VENCIDO días hábiles antes de $dia (Y-m-d de Bogotá). */
    public static function limiteVigencia(string $dia): string
    {
        $calendario = new CalendarioHabil;
        $limite = Carbon::createFromFormat('Y-m-d', $dia, (string) config('app.display_timezone'))->startOfDay();
        for ($i = 0; $i < self::DIAS_PREFIJO_VENCIDO; $i++) {
            $limite = $calendario->anteriorHabil($limite);
        }

        return $limite->format('Y-m-d');
    }

    /** Sin estado leído nunca, o el último es anterior a $limite (limiteVigencia()). */
    public function prefijoVencido(string $limite): bool
    {
        $ultimo = $this->ultimo_estado_fecha?->format('Y-m-d');

        return $ultimo === null || $ultimo < $limite;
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
            'sin_prefijo_posible' => 'boolean',
            'sin_prefijo_posible_at' => 'datetime',
            'prefijo_generado_intento_at' => 'datetime',
            'prefijo_generado_fallos' => 'integer',
        ];
    }
}
