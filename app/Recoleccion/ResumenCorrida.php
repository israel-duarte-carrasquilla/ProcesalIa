<?php

namespace App\Recoleccion;

use Illuminate\Support\Facades\Cache;

/**
 * Conteos de una corrida de estados (solo números: nunca radicados ni nombres). Los de despacho
 * los pone CorridaEstados; los de cada juzgado, sus trabajos DescargarEstadoDespacho, que suman en
 * la caché con el id de la corrida (conTrabajos() los lee: completos si la corrida fue en línea,
 * o los de los trabajos ya terminados si fue a la cola).
 *
 * Cada corrida se registra (registrar()) con sus conteos propios: la última (CLAVE_ULTIMA) y las
 * del día de Bogotá en que corrió (PREFIJO_DIA), para /plataforma/recolector. La página suma los
 * conteos de los trabajos al leerlas (una sola lectura de la caché para todas).
 */
final class ResumenCorrida
{
    public const CAMPOS = [
        'juzgados', 'estadosEncontrados', 'estadosLeidos', 'estadosIncompletos', 'filasSeguidas',
        'casosPrioritaria', 'sinFormato', 'sinPrefijo', 'porRadicado', 'fallidos', 'prefijoSinResultados',
    ];

    private const TTL_HORAS = 48;

    public const CLAVE_ULTIMA = 'corridas-estados:ultima';

    /** + Y-m-d (Bogotá) del día en que corrió: lista de corridas de ese día, en orden. */
    public const PREFIJO_DIA = 'corridas-estados:dia:';

    /** Hora (ISO 8601, UTC) en que se registró la corrida; null si no se ha registrado. */
    public ?string $inicio = null;

    /** Juzgados con prefijo cuyo estado se buscó (un trabajo por juzgado). */
    public int $juzgados = 0;

    public int $estadosEncontrados = 0;

    public int $estadosLeidos = 0;

    public int $estadosIncompletos = 0;

    public int $filasSeguidas = 0;

    public int $casosPrioritaria = 0;

    public int $sinFormato = 0;

    public int $sinPrefijo = 0;

    /** Casos mandados a revisión por radicado. */
    public int $porRadicado = 0;

    /** Juzgados cuyo estado no se pudo consultar (portal caído, sin PDF...): van por radicado. */
    public int $fallidos = 0;

    /** Juzgados cuyo último estado leído es viejo (o nunca): sus casos fueron también por radicado. */
    public int $prefijoSinResultados = 0;

    public function __construct(public readonly string $corridaId, public readonly string $dia) {}

    /** Suma un conteo de un trabajo de la corrida $corridaId (sin id: no hace nada). */
    public static function sumar(?string $corridaId, string $campo, int $n = 1): void
    {
        if ($corridaId === null || $n === 0) {
            return;
        }
        $clave = self::clave($corridaId, $campo);
        Cache::add($clave, 0, now()->addHours(self::TTL_HORAS));
        Cache::increment($clave, $n);
    }

    /** Copia con los conteos propios más los que sumaron los trabajos. */
    public function conTrabajos(): self
    {
        return self::conTrabajosDe([$this])[0];
    }

    /**
     * Copias de $resumenes con los conteos de sus trabajos, en una sola lectura de la caché.
     *
     * @param  list<self>  $resumenes
     * @return list<self>
     */
    public static function conTrabajosDe(array $resumenes): array
    {
        $claves = [];
        foreach ($resumenes as $r) {
            foreach (self::CAMPOS as $campo) {
                $claves[] = self::clave($r->corridaId, $campo);
            }
        }
        $valores = $claves === [] ? [] : Cache::many($claves);

        return array_map(function (self $r) use ($valores) {
            $copia = clone $r;
            foreach (self::CAMPOS as $campo) {
                $copia->{$campo} += (int) ($valores[self::clave($r->corridaId, $campo)] ?? 0);
            }

            return $copia;
        }, $resumenes);
    }

    /**
     * Registra la corrida con sus conteos propios (sin los de los trabajos, que se suman al leer):
     * como la última y en la lista del día de Bogotá de hoy. Solo números y el id.
     */
    public function registrar(): void
    {
        $this->inicio = now()->utc()->toIso8601String();
        $fila = ['id' => $this->corridaId, 'dia' => $this->dia, 'inicio' => $this->inicio];
        foreach (self::CAMPOS as $campo) {
            $fila[$campo] = $this->{$campo};
        }
        $clave = self::PREFIJO_DIA.now()->setTimezone('America/Bogota')->format('Y-m-d');
        $lista = Cache::get($clave);
        $lista = is_array($lista) ? $lista : [];
        $lista[] = $fila;
        Cache::put($clave, $lista, now()->addHours(self::TTL_HORAS));
        Cache::forever(self::CLAVE_ULTIMA, $fila);
    }

    /** Última corrida registrada, con los conteos de sus trabajos; null si no hay. */
    public static function ultima(): ?self
    {
        $fila = Cache::get(self::CLAVE_ULTIMA);

        return is_array($fila) ? self::conTrabajosDe([self::deFila($fila)])[0] : null;
    }

    /**
     * Corridas registradas el día $dia (Y-m-d de Bogotá), en orden, con los conteos de sus trabajos.
     *
     * @return list<self>
     */
    public static function delDia(string $dia): array
    {
        $lista = Cache::get(self::PREFIJO_DIA.$dia);
        if (! is_array($lista)) {
            return [];
        }

        return self::conTrabajosDe(array_values(array_map(fn (array $f) => self::deFila($f), array_filter($lista, 'is_array'))));
    }

    /** @param  array<string, mixed>  $fila */
    private static function deFila(array $fila): self
    {
        $r = new self((string) $fila['id'], (string) $fila['dia']);
        $r->inicio = isset($fila['inicio']) ? (string) $fila['inicio'] : null;
        foreach (self::CAMPOS as $campo) {
            $r->{$campo} = (int) ($fila[$campo] ?? 0);
        }

        return $r;
    }

    private static function clave(string $corridaId, string $campo): string
    {
        return "corrida-estados:{$corridaId}:{$campo}";
    }
}
