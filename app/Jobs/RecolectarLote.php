<?php

namespace App\Jobs;

use App\Recoleccion\CanalCpnu;
use App\Recoleccion\ColasEstados;
use App\Recoleccion\PlanificadorRecoleccion;
use App\Recoleccion\ReconciliadorCaso;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Recolecta un lote de casos. Producción usa la cola database (worker por cron cada 5 min con
 * --max-time=290): $timeout < retry_after (DB_QUEUE_RETRY_AFTER = 360) para que otro worker no
 * lo tome de nuevo mientras corre.
 *
 * Tope de concurrencia: cada lote toma uno de los puestos "recoleccion-worker-slot-{n}"
 * (n = 1..fuentes.recoleccion.max_workers). Si todos están ocupados, el lote vuelve a la cola
 * con release(60) sin correr; así los workers del cron no se apilan contra la Rama Judicial.
 *
 * Intentos: un release cuenta como intento, así que no se usa $tries. retryUntil (+2 h desde
 * el despacho) limita cuánto puede esperar un puesto, y maxExceptions = 1 conserva "una sola
 * ejecución fallida": la primera excepción (o el timeout, por failOnTimeout) lo marca fallido y
 * la próxima corrida programada lo repite.
 *
 * Canal de CPNU (Plan 2c, Task 4): todo lote que consulta CPNU toma además el lock compartido
 * `cpnu-canal` (CanalCpnu), en las dos colas: nunca hay dos lotes hablando con CPNU. La prioritaria
 * no usa los puestos de recolección (tiene su worker) y espera el canal en curso (o vuelve en
 * ESPERA_PRIORITARIA s); un lote de recolección no empieza (una copia con retraso, sin release en
 * bucle), y cede el canal entre casos (el resto va en un lote nuevo), si hay un prioritario esperando.
 *
 * Falla: failed() reencola los casos que no alcanzó (5 min; tope de 6 h desde el despacho original).
 *
 * Seguimiento: si una fuente estaba bloqueada (incidente o enfriamiento de CPNU), el
 * planificador encola un lote de seguimiento con esos casos y solo esa fuente, disponible desde
 * $disponibleDesde. $origen es el despacho del lote original (tope de 6 h para los seguimientos).
 */
class RecolectarLote implements ShouldQueue
{
    use Queueable;

    public const PREFIJO_PUESTO = 'recoleccion-worker-slot-';

    /** Nombre en el payload de los seguimientos ("displayName"); así se cuentan aparte en `jobs`. */
    public const NOMBRE_SEGUIMIENTO = 'RecolectarLote:seguimiento:';

    public const ESPERA_SIN_PUESTO = 60;

    public const HORAS_DE_ESPERA = 2;

    /** Un lote prioritario que encuentra el canal de CPNU ocupado vuelve en estos segundos. */
    public const ESPERA_PRIORITARIA = 5;

    /** Un lote de recolección que cede el canal a la prioritaria (o su resto) vuelve en estos segundos. */
    public const ESPERA_CEDE = 30;

    /** Cola de los casos que aparecieron en un estado (Plan 2c); worker propio (docs/runbook.md §8). */
    public const COLA_PRIORITARIA = 'prioritaria';

    public const NOMBRE_PRIORITARIA = 'RecolectarLote:prioritaria';

    /** Propósitos (claves "lote pendiente" por caso, que el lote suelta al hacer cada caso). */
    public const POR_RADICADO = 'por-radicado';

    public const CONFIRMACION = 'confirmacion';

    /** Lote solo de portal por radicado en la cola 'portal' (Task 11; clave lote-pendiente:portal:{caso}). */
    public const PORTAL = 'portal';

    /** Lote nocturno de actuaciones tardías (RevisionTardias, desde ConfirmacionContinua): revisión ligera que lee la página de actuaciones. */
    public const TARDIAS = 'tardias';

    /** Lote del portal de la garantía de la mañana (cola portal-ventana, ColasEstados::portal()). */
    public const PORTAL_VENTANA = 'portal-ventana';

    /** Un lote que falla reencola sus casos pendientes en estos minutos. */
    public const ESPERA_FALLA_MIN = 5;

    public const PREFIJO_HECHOS = 'recolectar-lote:hechos:';

    public const PREFIJO_EN_CURSO = 'recolectar-lote:en-curso:';

    public int $timeout = 300;

    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /**
     * Timestamp del despacho del lote original. Con valor por defecto (y $disponibleDesde fuera
     * del constructor): un lote serializado antes de estas propiedades se deserializa sin ellas y
     * corre como lote normal, con origen = cuando corre.
     */
    public ?int $origen = null;

    /** Timestamp desde el que corre un lote de seguimiento; null en los lotes normales. */
    public ?int $disponibleDesde = null;

    /** Origen prioritaria: casos que aparecieron en un estado leído, en la cola 'prioritaria'. */
    public bool $prioritaria = false;

    /** POR_RADICADO, CONFIRMACION, PORTAL, PORTAL_VENTANA, TARDIAS o null (los seguimientos no llevan). */
    public ?string $proposito = null;

    /** Seguimiento de un lote TARDIAS: sigue leyendo la página de actuaciones (sin el propósito ni sus claves). */
    public bool $revisarPagina = false;

    /**
     * Revisión ligera de CPNU (Task 11): una petición por radicado si nada cambió. La llevan los
     * lotes de confirmación y por radicado (para()) y sus copias y seguimientos; la prioritaria,
     * la carga inicial y los manuales siguen completos.
     */
    public bool $ligera = false;

    /** Identidad del lote (para anotar sus casos hechos y que failed() no los repita). */
    public string $loteId = '';

    /**
     * @param  list<int>  $casoIds
     * @param  list<string>  $fuentes
     * @param  ?int  $origen  timestamp del lote original (un seguimiento conserva el de su origen)
     * @param  ?int  $disponibleDesde  timestamp; solo en los lotes de seguimiento
     */
    public function __construct(public array $casoIds, public array $fuentes, ?int $origen = null, ?int $disponibleDesde = null)
    {
        $this->origen = $origen ?? now()->getTimestamp();
        $this->disponibleDesde = $disponibleDesde;
        $this->loteId = (string) Str::uuid();
        // Cola propia: un lote largo no frena los correos (worker aparte, ver docs/runbook.md §8).
        $this->onQueue((string) config('fuentes.recoleccion.cola', 'recoleccion'));
    }

    /**
     * Lote de origen prioritaria (casos que aparecieron en un estado), con ambas fuentes, en la
     * cola 'prioritaria'.
     *
     * @param  list<int>  $casoIds
     */
    public static function prioritaria(array $casoIds): self
    {
        $lote = new self(array_values($casoIds), ReconciliadorCaso::FUENTES);
        $lote->prioritaria = true;
        $lote->onQueue(self::COLA_PRIORITARIA);

        return $lote;
    }

    /**
     * Lote solo de portal por radicado (Task 11), en la cola 'portal' (worker propio): no toma el
     * canal de CPNU ni los puestos de recolección; la pausa es la del portal (PORTAL_PAUSA_MS).
     *
     * @param  list<int>  $casoIds
     */
    public static function portal(array $casoIds, bool $ventana = false): self
    {
        $lote = new self(array_values($casoIds), ['portal']);
        $lote->proposito = $ventana ? self::PORTAL_VENTANA : self::PORTAL;
        $lote->onQueue($ventana ? self::colaPortalVentana() : self::colaPortal());

        return $lote;
    }

    public static function colaPortal(): string
    {
        return (string) config('fuentes.recoleccion.cola_portal', 'portal');
    }

    /** Cola que el worker del portal atiende antes que colaPortal() (garantía de la mañana). */
    public static function colaPortalVentana(): string
    {
        return (string) config('fuentes.recoleccion.cola_portal_ventana', 'portal-ventana');
    }

    /** ¿Corre en la cola 'portal'? (sin puestos de recolección). */
    public function enColaPortal(): bool
    {
        return in_array($this->queue, [self::colaPortal(), self::colaPortalVentana()], true);
    }

    public function esSeguimiento(): bool
    {
        return $this->disponibleDesde !== null;
    }

    public function displayName(): string
    {
        if ($this->prioritaria) {
            return self::NOMBRE_PRIORITARIA;
        }

        if ($this->esSeguimiento()) {
            return self::NOMBRE_SEGUIMIENTO.implode(',', $this->fuentes);
        }

        return $this->proposito !== null ? 'RecolectarLote:'.$this->proposito : static::class;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::HORAS_DE_ESPERA);
    }

    public function handle(PlanificadorRecoleccion $planificador): void
    {
        // Un seguimiento que llega antes de tiempo (p. ej. con la cola sync) vuelve a esperar.
        $faltan = (int) $this->disponibleDesde - now()->getTimestamp();
        if ($this->esSeguimiento() && $faltan > 0) {
            $this->release($faltan);

            return;
        }
        $usaCpnu = in_array('cpnu', $this->fuentes, true);
        // La corrida de estados va primero en el portal: un lote de la cola portal no empieza.
        if ($this->enColaPortal() && ColasEstados::estadosEsperando()) {
            dispatch($this->copia($this->casoIds, self::ESPERA_CEDE));

            return;
        }
        // La prioritaria va primero: un lote de recolección no empieza si hay uno esperando. No se
        // libera en bucle: una copia con retraso (retryUntil nuevo) y este termina bien.
        if (! $this->prioritaria && $usaCpnu && CanalCpnu::prioritariaEsperando()) {
            dispatch($this->copia($this->casoIds, self::ESPERA_CEDE));

            return;
        }
        // La prioritaria y la cola portal tienen su propio worker: no usan los puestos de recolección.
        $sinPuesto = $this->prioritaria || $this->enColaPortal();
        $puesto = $sinPuesto ? null : $this->tomarPuesto();
        if (! $sinPuesto && $puesto === null) {
            $this->release(self::ESPERA_SIN_PUESTO);

            return;
        }
        // La prioritaria espera el canal en curso (sigue reservada: cuenta como "esperando" y el lote
        // de recolección cede en su próximo caso); si no llega, vuelve en ESPERA_PRIORITARIA s.
        $espera = $this->prioritaria ? max(0, (int) config('fuentes.cpnu.espera_canal_prioritaria', 90)) : 0;
        $canal = $usaCpnu ? CanalCpnu::tomar($this->timeout + 30, $espera) : null;
        if ($usaCpnu && $canal === null) {
            $puesto?->release();
            if ($this->prioritaria) {
                $this->release(self::ESPERA_PRIORITARIA);
            } else {
                dispatch($this->copia($this->casoIds, self::ESPERA_CEDE));
            }

            return;
        }
        $t0 = now()->getTimestamp();
        try {
            if ($this->esSeguimiento()) {
                // Libera sus claves antes de correr: si la fuente sigue bloqueada, se reencola.
                foreach ($this->fuentes as $fuente) {
                    foreach ($this->casoIds as $id) {
                        Cache::forget(PlanificadorRecoleccion::claveSeguimiento($fuente, $id, $this->prioritaria));
                    }
                }
            }
            $planificador->recolectarLote(
                $this->casoIds,
                $this->fuentes,
                Carbon::createFromTimestamp($this->origen ?? now()->getTimestamp()),
                $this->esSeguimiento(),
                $this->prioritaria,
                $this,
            );
        } finally {
            if ($canal !== null) {
                CanalCpnu::soltar($canal);
                CanalCpnu::registrarUso($this->cuentaDelCanal(), now()->getTimestamp() - $t0);
            }
            $puesto?->release();
        }
    }

    /**
     * Entre caso y caso: ¿cede? Un lote de recolección con CPNU, el canal a la prioritaria; un lote de
     * la cola portal, el portal a la corrida de estados.
     */
    public function debeCeder(): bool
    {
        if ($this->enColaPortal()) {
            return ColasEstados::estadosEsperando();
        }

        return ! $this->prioritaria && in_array('cpnu', $this->fuentes, true) && CanalCpnu::prioritariaEsperando();
    }

    /**
     * El lote terminó con este caso: suelta su clave de "lote pendiente" (el siguiente envío con el
     * mismo propósito ya puede encolarlo) y lo anota para failed().
     */
    public function hecho(int $casoId): void
    {
        foreach ($this->propositosPendientes() as $p) {
            Cache::forget(self::clavePendiente($p, $casoId));
        }
        $clave = self::PREFIJO_HECHOS.$this->loteId;
        $hechos = (array) Cache::get($clave, []);
        $hechos[] = $casoId;
        Cache::put($clave, $hechos, now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1));
    }

    /**
     * Falla (excepción, timeout o reintentos agotados): los casos que no alcanzó vuelven en un lote
     * nuevo de la misma cola en ESPERA_FALLA_MIN; pasadas HORAS_SEGUIMIENTO desde el despacho
     * original se abandonan (warning y revisión 'omitido' por caso y fuente). Nunca se pierden.
     */
    public function failed(?Throwable $e = null): void
    {
        $hechos = array_map('intval', (array) Cache::pull(self::PREFIJO_HECHOS.$this->loteId, []));
        $enCurso = Cache::pull(self::PREFIJO_EN_CURSO.$this->loteId);
        $restantes = array_values(array_diff($this->casoIds, $hechos));
        if ($restantes === []) {
            return;
        }
        // El caso que corría cuando falló va en un lote propio: si él es el problema, no frena a
        // los demás, y al tope de 6 h solo se abandona él.
        $grupos = is_int($enCurso) && in_array($enCurso, $restantes, true) && count($restantes) > 1
            ? [[$enCurso], array_values(array_diff($restantes, [$enCurso]))]
            : [$restantes];
        $limite = Carbon::createFromTimestamp($this->origen ?? now()->getTimestamp())->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO);
        foreach ($grupos as $ids) {
            if (now()->addMinutes(self::ESPERA_FALLA_MIN)->gt($limite)) {
                foreach ($this->propositosPendientes() as $p) {
                    foreach ($ids as $id) {
                        Cache::forget(self::clavePendiente($p, $id));
                    }
                }
                app(PlanificadorRecoleccion::class)->abandonarLote($ids, $this->fuentes);

                continue;
            }
            dispatch($this->copia($ids, self::ESPERA_FALLA_MIN * 60));
        }
    }

    /** El lote empieza este caso (si falla en medio, failed() lo separa de los demás). */
    public function enCurso(int $casoId): void
    {
        Cache::put(self::PREFIJO_EN_CURSO.$this->loteId, $casoId, now()->addHours(PlanificadorRecoleccion::HORAS_SEGUIMIENTO + 1));
    }

    /**
     * Lote nuevo (otro loteId y retryUntil) con estos casos y lo mismo que este: fuentes, origen,
     * cola, prioritaria, propósito y, si es seguimiento, disponible desde el retraso.
     *
     * @param  list<int>  $casoIds
     */
    public function copia(array $casoIds, int $retrasoSegundos): self
    {
        $hasta = now()->addSeconds($retrasoSegundos);
        $lote = new self(array_values($casoIds), $this->fuentes, $this->origen, $this->esSeguimiento() ? $hasta->getTimestamp() : null);
        $lote->prioritaria = $this->prioritaria;
        $lote->proposito = $this->proposito;
        $lote->revisarPagina = $this->revisarPagina;
        $lote->ligera = $this->ligera;
        $lote->onQueue($this->queue);
        $lote->delay($hasta);

        return $lote;
    }

    /**
     * Cuenta del canal de CPNU donde se anota el uso del lote. La confirmación y la lectura nocturna
     * (que usa la capacidad libre de la confirmación) no se descuentan de la capacidad de la hora
     * siguiente; los demás lotes y todos los seguimientos sí (ConfirmacionContinua::tamano).
     */
    public function cuentaDelCanal(): string
    {
        return ! $this->esSeguimiento() && in_array($this->proposito, [self::CONFIRMACION, self::TARDIAS], true)
            ? CanalCpnu::CONFIRMACION : CanalCpnu::OTROS;
    }

    /** ¿Lee la página de actuaciones de las instancias de turno (RevisionTardias)? */
    public function leePagina(): bool
    {
        return $this->proposito === self::TARDIAS || $this->revisarPagina;
    }

    /**
     * Claves de "lote pendiente" que suelta el caso al terminar: la de su propósito y, en un lote
     * TARDIAS, también la de confirmación (ConfirmacionContinua pone las dos a cada caso de esos lotes).
     *
     * @return list<string>
     */
    private function propositosPendientes(): array
    {
        return match ($this->proposito) {
            null => [],
            self::TARDIAS => [self::TARDIAS, self::CONFIRMACION],
            default => [$this->proposito],
        };
    }

    /**
     * Marca el propósito del lote: sus claves se sueltan al hacerse cada caso. POR_RADICADO,
     * CONFIRMACION y TARDIAS son revisiones de rutina: CPNU va ligera.
     */
    public function para(string $proposito): self
    {
        $this->proposito = $proposito;
        $this->ligera = in_array($proposito, [self::POR_RADICADO, self::CONFIRMACION, self::TARDIAS], true);

        return $this;
    }

    /** Con $prefijo, solo el prefijo de la clave (sin el caso). */
    public static function clavePendiente(string $proposito, int $casoId, bool $prefijo = false): string
    {
        return "lote-pendiente:{$proposito}:".($prefijo ? '' : $casoId);
    }

    /**
     * Lote con los casos que no alcanzó a correr un lote sin instancia de trabajo (llamada directa
     * al planificador): mismas fuentes, origen y clase, disponible en ESPERA_CEDE segundos.
     *
     * @param  list<int>  $casoIds
     */
    public static function resto(array $casoIds, array $fuentes, int $origen, bool $seguimiento, bool $prioritaria): self
    {
        $base = new self([], array_values($fuentes), $origen, $seguimiento ? now()->getTimestamp() : null);
        if ($prioritaria) {
            $base->prioritaria = true;
            $base->onQueue(self::COLA_PRIORITARIA);
        }

        return $base->copia($casoIds, self::ESPERA_CEDE);
    }

    /** Primer puesto libre; el lock dura algo más que el timeout por si el worker muere sin soltarlo. */
    private function tomarPuesto(): ?Lock
    {
        $max = max(1, (int) config('fuentes.recoleccion.max_workers', 1));
        for ($n = 1; $n <= $max; $n++) {
            $lock = Cache::lock(self::PREFIJO_PUESTO.$n, $this->timeout + 30);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }
}
