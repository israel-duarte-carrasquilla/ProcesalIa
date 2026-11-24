<?php

namespace App\Importacion;

class ResultadoImportacion
{
    /** @var list<array<string, mixed>> */
    private array $filas = [];

    /** @param array<string, mixed> $fila */
    public function agregar(array $fila): void
    {
        $this->filas[] = $fila;
    }

    /** @return list<array<string, mixed>> */
    public function filas(): array
    {
        return $this->filas;
    }

    public function importadas(): int
    {
        return $this->contar('importada');
    }

    public function repetidas(): int
    {
        return $this->contar('repetida');
    }

    public function revisar(): int
    {
        return $this->contar('revisar');
    }

    public function rechazadas(): int
    {
        return $this->contar('rechazada');
    }

    private function contar(string $estado): int
    {
        return count(array_filter($this->filas, fn ($f) => $f['estado'] === $estado));
    }
}
