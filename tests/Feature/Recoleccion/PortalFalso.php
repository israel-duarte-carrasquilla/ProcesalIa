<?php

namespace Tests\Feature\Recoleccion;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use App\Fuentes\Portal\TextoPdf;
use DateTimeImmutable;
use DateTimeZone;

/** Doble de prueba del portal: sin HTTP. */
class PortalFalso extends ClientePortal
{
    /** @var array<string, list<ResultadoPortal>|ErrorFuente> */
    public array $resultados = [];

    /** @var list<string> */
    public array $llamadas = [];

    /** @var array<int, true> fileEntryId cuyo PDF falla */
    public array $pdfFalla = [];

    /** @var ?callable(string): void se llama en cada búsqueda (p. ej. para simular algo que pasa a mitad del lote) */
    public $alBuscar = null;

    /** @var array<int, string> fileEntryId => bytes del PDF que devuelve descargarPdf() */
    public array $pdfs = [];

    public function buscar(string $radicado23): array
    {
        $this->llamadas[] = "buscar:{$radicado23}";
        if ($this->alBuscar !== null) {
            ($this->alBuscar)($radicado23);
        }
        $r = $this->resultados[$radicado23] ?? [];
        if ($r instanceof \Throwable) {
            throw $r;
        }

        return $r;
    }

    /** @var array<string, list<ResultadoPortal>|ErrorFuente> consulta => primera página */
    public array $primeraPagina = [];

    public function buscarPrimeraPagina(string $consulta): array
    {
        $this->llamadas[] = "pagina:{$consulta}";
        if ($this->alBuscar !== null) {
            ($this->alBuscar)($consulta);
        }
        $r = $this->primeraPagina[$consulta] ?? $this->resultados[$consulta] ?? [];
        if ($r instanceof \Throwable) {
            throw $r;
        }

        return $r;
    }

    public function urlPdf(ResultadoPortal $r): ?string
    {
        $this->llamadas[] = 'pdf:'.($r->fileEntryId ?? $r->clave());
        if (isset($this->pdfFalla[$r->fileEntryId])) {
            throw new ErrorFuente(ErrorFuente::HTTP, 'HTTP 500 en la vista', 'portal');
        }

        return "https://portal.test/documents/1/2/{$r->fileEntryId}.pdf";
    }

    public function descargarPdf(string $url, int $maxBytes = TextoPdf::MAX_BYTES): string
    {
        $id = preg_match('#/(\d+)\.pdf$#', $url, $m) ? (int) $m[1] : 0;
        $this->llamadas[] = "descargar:{$id}";

        return $this->pdfs[$id] ?? throw new ErrorFuente(ErrorFuente::HTTP, 'HTTP 404 en el PDF', 'portal', httpStatus: 404);
    }

    /** @return list<string> */
    public function llamadasDe(string $tipo): array
    {
        return array_values(array_filter($this->llamadas, fn ($l) => str_starts_with($l, $tipo.':')));
    }

    /** $subidaBogota: 'Y-m-d H:i' hora de Bogotá. */
    public static function resultado(int $id, string $titulo, ?string $subidaBogota = '2026-05-18 09:17', ?string $extracto = null, string $autor = 'Funcionario'): ResultadoPortal
    {
        $subida = $subidaBogota === null ? null
            : (new DateTimeImmutable($subidaBogota, new DateTimeZone('America/Bogota')))->setTimezone(new DateTimeZone('UTC'));

        return new ResultadoPortal($id, $titulo, $subida, $autor, $extracto, "https://portal.test/vista?fileEntryId={$id}");
    }
}
