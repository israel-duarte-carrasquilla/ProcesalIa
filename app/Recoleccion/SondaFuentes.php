<?php

namespace App\Recoleccion;

use App\Fuentes\Cpnu\ClienteCpnu;
use App\Fuentes\Cpnu\ErrorFuente;
use App\Fuentes\Portal\ClientePortal;
use InvalidArgumentException;

/**
 * Consulta liviana a una fuente con el radicado de control (config fuentes.monitor).
 * Éxito = respuesta interpretable, aunque no traiga resultados. Fallo = cualquier ErrorFuente
 * (timeout, conexión, HTTP 5xx, formato). Un error que no es ErrorFuente se propaga: es un
 * fallo nuestro, no de la Rama Judicial, y no debe contar como caída.
 */
class SondaFuentes
{
    /** @return string|null null si la fuente respondió; si no, "tipo: mensaje" */
    public function probar(string $fuente): ?string
    {
        if (! in_array($fuente, MonitorDisponibilidad::FUENTES, true)) {
            throw new InvalidArgumentException("Fuente desconocida: {$fuente}");
        }
        $radicado = (string) config('fuentes.monitor.radicado_control');
        $timeout = max(1, (int) config('fuentes.monitor.timeout', 20));
        $previa = config("fuentes.{$fuente}");
        config([
            "fuentes.{$fuente}.timeout" => $timeout,
            "fuentes.{$fuente}.timeout_conexion" => min($timeout, (int) ($previa['timeout_conexion'] ?? 10)),
            "fuentes.{$fuente}.reintentos" => 0,
        ]);

        try {
            $fuente === 'cpnu'
                ? app(ClienteCpnu::class)->buscarPorRadicado($radicado)
                : app(ClientePortal::class)->buscar($radicado);

            return null;
        } catch (ErrorFuente $e) {
            return "{$e->tipo}: {$e->getMessage()}";
        } finally {
            config(["fuentes.{$fuente}" => $previa]);
        }
    }
}
