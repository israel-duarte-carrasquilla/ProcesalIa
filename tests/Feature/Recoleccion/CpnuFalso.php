<?php

namespace Tests\Feature\Recoleccion;

use App\Fuentes\Cpnu\ActuacionCpnu;
use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\DetalleCpnu;
use App\Fuentes\Cpnu\DocumentoCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Cpnu\ProcesoCpnu;
use App\Fuentes\Cpnu\ResultadoActuaciones;
use App\Fuentes\Cpnu\SujetoCpnu;

/** Doble de prueba de CPNU: sin HTTP, con datos en memoria y registro de llamadas. */
class CpnuFalso extends ClienteCpnu
{
    /** @var array<string, list<ProcesoCpnu>|ErrorFuente> */
    public array $procesos = [];

    /** @var array<int, DetalleCpnu> */
    public array $detalles = [];

    /** @var array<int, ErrorFuente> error que lanza detalle() para ese proceso */
    public array $detalleError = [];

    /** @var array<int, list<SujetoCpnu>> */
    public array $sujetos = [];

    /** @var array<int, list<ActuacionCpnu>> en orden ascendente */
    public array $actuaciones = [];

    /** @var array<int, list<DocumentoCpnu>|ErrorFuente> */
    public array $documentos = [];

    /** Simula que la paginación no encontró el id conocido. */
    public bool $noEncontrarConocido = false;

    /** @var list<string> */
    public array $llamadas = [];

    /** Actuaciones por página de la lista de CPNU (la real trae 40). */
    public int $porPagina = 40;

    /** @var list<array{0: int, 1: ?int}> (idProceso, último id conocido) de cada actuacionesHasta */
    public array $actuacionesDesde = [];

    /** @var ?callable(string): void se llama en cada búsqueda */
    public $antesDeBuscar = null;

    public function buscarPorRadicado(string $radicado23): array
    {
        $this->llamadas[] = "buscar:{$radicado23}";
        if ($this->antesDeBuscar !== null) {
            ($this->antesDeBuscar)($radicado23);
        }
        $r = $this->procesos[$radicado23] ?? [];
        if ($r instanceof \Throwable) {
            throw $r;
        }

        return $r;
    }

    public function detalle(int $idProceso): DetalleCpnu
    {
        $this->llamadas[] = "detalle:{$idProceso}";
        if (isset($this->detalleError[$idProceso])) {
            throw $this->detalleError[$idProceso];
        }

        return $this->detalles[$idProceso] ?? throw new ErrorFuente(ErrorFuente::HTTP, "sin detalle {$idProceso}");
    }

    public function sujetos(int $idProceso): array
    {
        $this->llamadas[] = "sujetos:{$idProceso}";

        return $this->sujetos[$idProceso] ?? [];
    }

    public function actuacionesHasta(int $idProceso, ?int $ultimoIdConocido): ResultadoActuaciones
    {
        $this->llamadas[] = "actuaciones:{$idProceso}";
        $this->actuacionesDesde[] = [$idProceso, $ultimoIdConocido];
        $todas = $this->actuaciones[$idProceso] ?? [];
        if ($this->noEncontrarConocido) {
            return new ResultadoActuaciones($todas, false);
        }
        // La lista de CPNU es el arreglo al revés (la más nueva primero), en páginas de $porPagina.
        $lista = array_values(array_reverse($todas));
        $nuevas = [];
        $resto = [];
        $encontro = $ultimoIdConocido === null;
        foreach ($lista as $k => $a) {
            if ($a->idRegActuacion === $ultimoIdConocido) {
                $encontro = true;
                // Como el cliente real: el resto de esa misma página, aparte.
                $finPagina = intdiv($k, $this->porPagina) * $this->porPagina + $this->porPagina;
                $resto = array_slice($lista, $k + 1, $finPagina - $k - 1);
                break;
            }
            $nuevas[] = $a;
        }

        return new ResultadoActuaciones(array_reverse($nuevas), $encontro, array_reverse($resto));
    }

    public function documentosActuacion(int $idRegActuacion): array
    {
        $this->llamadas[] = "documentos:{$idRegActuacion}";
        $r = $this->documentos[$idRegActuacion] ?? [];
        if ($r instanceof ErrorFuente) {
            throw $r;
        }

        return $r;
    }

    public function urlDescarga(int $idRegDocumento): string
    {
        return "https://cpnu.test/Descarga/Documento/{$idRegDocumento}";
    }

    /** @return list<string> */
    public function llamadasDe(string $tipo): array
    {
        return array_values(array_filter($this->llamadas, fn ($l) => str_starts_with($l, $tipo.':')));
    }

    // --- Constructores de datos ---

    public static function nuevoProceso(int $id, string $radicado, ?string $fechaUltima = '2026-05-16', bool $privado = false): ProcesoCpnu
    {
        return new ProcesoCpnu($id, $id + 1000, $radicado, '2024-01-10', $fechaUltima, 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN', 'ANTIOQUIA', $privado ? '--- [ PROCESO PRIVADO ] ---' : 'Demandante: A | Demandado: B', $privado);
    }

    public static function nuevoDetalle(int $id, string $radicado, ?string $cod = '050013103001', string $despacho = 'JUZGADO 001 CIVIL DEL CIRCUITO DE MEDELLIN'): DetalleCpnu
    {
        return new DetalleCpnu($id, $radicado, $cod, $despacho, 'Ponente X', 'Declarativo', 'Verbal', 'Sin subclase', null, 'Despacho', '2024-01-10', '2026-05-16');
    }

    public static function nuevaActuacion(int $id, string $nombre, ?string $fechaActuacion, ?string $fechaRegistro, ?string $fechaInicial = null, ?string $fechaFinal = null, bool $conDocumentos = false, ?int $cons = null): ActuacionCpnu
    {
        return new ActuacionCpnu($id, $cons ?? $id, $fechaActuacion, $nombre, null, $fechaInicial, $fechaFinal, $fechaRegistro, null, $conDocumentos);
    }
}
