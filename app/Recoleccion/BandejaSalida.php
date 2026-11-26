<?php

namespace App\Recoleccion;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Transacción con bandeja de salida (spec 6.4): cada evento se guarda en novedades_pendientes
 * dentro de la misma transacción que la fila nueva y se despacha al confirmar; nunca se pierde.
 * La comparten los reconciliadores de un mismo ReconciliadorCaso.
 */
final class BandejaSalida
{
    /** @var list<int> ids de novedades_pendientes de la transacción en curso */
    private array $lote = [];

    public function __construct(private readonly DespachadorNovedades $despachador) {}

    /**
     * Las novedades encoladas dentro se despachan cuando se confirma (si quien llama tiene una
     * transacción abierta, cuando confirme la suya).
     */
    public function transaccion(callable $trabajo): void
    {
        $this->lote = [];
        try {
            DB::transaction(function () use ($trabajo) {
                $this->lote = [];
                $trabajo();
            });
        } catch (Throwable $e) {
            $this->lote = [];
            throw $e;
        }
        $ids = $this->lote;
        $this->lote = [];
        if ($ids !== []) {
            DB::afterCommit(fn () => $this->despachador->despacharIds($ids));
        }
    }

    public function encolar(object $evento): void
    {
        $this->lote[] = DespachadorNovedades::encolar($evento);
    }
}
