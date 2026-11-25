<?php

namespace Tests\Feature\Recoleccion;

use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use App\Fuentes\Portal\ResultadoPortal;
use DateTimeImmutable;
use DateTimeZone;

/** Doble de prueba del portal: sin HTTP. */
class PortalFalso extends ClientePortal
{
    /** @var array<string, list<ResultadoPortal>|ErrorFuente> */
    public array $resultados = [];

    /** @var list<string> */
    public array $llamadas = [];

    public function buscar(string $radicado23): array
    {
        $this->llamadas[] = "buscar:{$radicado23}";
        $r = $this->resultados[$radicado23] ?? [];
        if ($r instanceof ErrorFuente) {
            throw $r;
        }

        return $r;
    }

    public function urlPdf(ResultadoPortal $r): ?string
    {
        $this->llamadas[] = "pdf:{$r->fileEntryId}";

        return "https://portal.test/documents/1/2/{$r->fileEntryId}.pdf";
    }

    /** $subidaBogota: 'Y-m-d H:i' hora de Bogotá. */
    public static function resultado(int $id, string $titulo, ?string $subidaBogota = '2026-05-18 09:17', ?string $extracto = null): ResultadoPortal
    {
        $subida = $subidaBogota === null ? null
            : (new DateTimeImmutable($subidaBogota, new DateTimeZone('America/Bogota')))->setTimezone(new DateTimeZone('UTC'));

        return new ResultadoPortal($id, $titulo, $subida, 'Funcionario', $extracto, "https://portal.test/vista?fileEntryId={$id}");
    }
}
