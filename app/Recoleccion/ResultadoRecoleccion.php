<?php

namespace App\Recoleccion;

/** Resumen de una recolección de un caso. */
final class ResultadoRecoleccion
{
    public int $nuevasInstancias = 0;

    public int $nuevasActuaciones = 0;

    public int $nuevasPublicaciones = 0;

    public int $nuevosDocumentos = 0;

    /** Asignaciones por_revisar resueltas al aparecer una instancia nueva. */
    public int $reasignadas = 0;

    /**
     * Fallas que cuentan para la disponibilidad de la fuente (buscarPorRadicado/buscar) o
     * errores internos (tipo 'interno'), por fuente (cpnu|portal|fijacion).
     *
     * @var array<string, list<array{tipo: string, mensaje: string}>>
     */
    public array $errores = [];

    /**
     * Fallas secundarias (detalle, sujetos, actuaciones, documentos, PDF): no marcan la fuente caída.
     *
     * @var array<string, list<array{tipo: string, mensaje: string}>>
     */
    public array $secundarios = [];

    /** @var array<string, list<string>> advertencias por fuente (no son caídas de la fuente) */
    public array $avisos = [];

    /** @var list<string> radicados completos sin procesos en CPNU (se siguen solo por el portal) */
    public array $soloPortal = [];

    /**
     * Fuentes cuya búsqueda falló por la fuente en sí (ErrorFuente::esFallaDeFuente()): el lote
     * no les pide nada más y deja los casos en un seguimiento.
     *
     * @var array<string, true>
     */
    public array $fuentesConFalla = [];

    /**
     * Fuentes cuya consulta de ESTE caso falló por la fuente (red, timeout, 5xx) sin bloquear el
     * lote (el portal: una búsqueda lenta no es el portal caído): el caso se reintenta una vez.
     *
     * @var array<string, true>
     */
    public array $reintentar = [];

    public function error(string $fuente, string $tipo, string $mensaje): void
    {
        $this->errores[$fuente][] = ['tipo' => $tipo, 'mensaje' => $mensaje];
    }

    public function secundario(string $fuente, string $tipo, string $mensaje): void
    {
        $this->secundarios[$fuente][] = ['tipo' => $tipo, 'mensaje' => $mensaje];
    }

    public function aviso(string $fuente, string $mensaje): void
    {
        $this->avisos[$fuente][] = $mensaje;
    }

    public function tieneErrores(string $fuente): bool
    {
        return ($this->errores[$fuente] ?? []) !== [];
    }

    public function totalNuevos(): int
    {
        return $this->nuevasInstancias + $this->nuevasActuaciones + $this->nuevasPublicaciones + $this->nuevosDocumentos;
    }
}
