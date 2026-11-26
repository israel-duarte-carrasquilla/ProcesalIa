<?php

namespace App\Fuentes\Portal;

use App\Dominio\Despachos\CodigoDespacho;
use App\Fuentes\Cpnu\ErrorFuente;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Catálogo de despachos de la portada pública del portal: los selects "despacho" (código y
 * nombre), "departamento", "entidad" y "especialidad" (código y nombre). El de municipio viene
 * vacío (se llena por AJAX) y no se usa. Sin I/O.
 */
class ParserCatalogoPortal
{
    /**
     * @return array{despachos: array<string, string>, departamentos: array<string, string>, entidades: array<string, string>, especialidades: array<string, string>, descartados: int}
     *
     * @throws ErrorFuente formato, si la página no trae el select de despachos
     */
    public function parsear(string $html): array
    {
        $dom = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new DOMXPath($dom);

        $despachos = [];
        $descartados = 0;
        $opciones = $this->opciones($xp, 'despacho');
        if ($opciones === null) {
            throw new ErrorFuente(ErrorFuente::FORMATO, 'La portada del portal no trae el select de despachos.', 'portal');
        }
        foreach ($opciones as [$valor, $texto]) {
            if (trim($valor) === '') {
                continue; // "Seleccione"
            }
            $codigo = CodigoDespacho::normalizar($valor);
            if ($codigo === null) {
                $descartados++;

                continue;
            }
            // "110013109032 - JUZGADO 032 ...": se quita el código del texto.
            $nombre = trim((string) preg_replace('/^\s*'.$codigo.'\s*-\s*/u', '', $texto));
            if ($nombre === '') {
                $descartados++;

                continue;
            }
            $despachos[$codigo] = $nombre;
        }

        return [
            'despachos' => $despachos,
            'departamentos' => $this->filtro($xp, 'departamento', 2),
            'entidades' => $this->filtro($xp, 'entidad', 2),
            'especialidades' => $this->filtro($xp, 'especialidad', 2),
            'descartados' => $descartados,
        ];
    }

    /** @return array<string, string> código de $digitos dígitos => nombre */
    private function filtro(DOMXPath $xp, string $id, int $digitos): array
    {
        $out = [];
        foreach ($this->opciones($xp, $id) ?? [] as [$valor, $texto]) {
            $valor = trim($valor);
            if (preg_match('/^\d{'.$digitos.'}$/', $valor) !== 1) {
                continue;
            }
            $nombre = trim((string) preg_replace('/^\s*'.$valor.'\s*-\s*/u', '', $texto));
            if ($nombre !== '') {
                $out[$valor] = $nombre;
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: string}>|null [valor, texto] de cada opción; null sin el select */
    private function opciones(DOMXPath $xp, string $id): ?array
    {
        $select = $xp->query('//select[@id="'.$id.'"]')->item(0);
        if (! $select instanceof DOMElement) {
            return null;
        }
        $out = [];
        foreach ($xp->query('.//option', $select) as $op) {
            if ($op instanceof DOMElement) {
                $texto = trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $op->textContent));
                $out[] = [str_replace("\u{A0}", ' ', $op->getAttribute('value')), $texto];
            }
        }

        return $out;
    }
}
