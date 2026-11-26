<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\DespachoPortal;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\Publicacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreaEscenarios;

/**
 * Escenario de estados por juzgado (Plan 2c). Todo sintético: juzgados, radicados, nombres, PDF
 * y HTML del portal.
 */
trait EscenarioEstados
{
    use CreaEscenarios;

    protected const FAM9 = 'JUZGADO 009 DE FAMILIA DE BARRANQUILLA';

    protected const PREF_FAM9 = 'juzgado de circuito - familia 009 barranquilla';

    protected const JUZGADO_FAM9 = 'Juzgado De Circuito - Familia 009 Barranquilla';

    protected const CIV4 = 'JUZGADO 004 CIVIL MUNICIPAL DE SOLEDAD';

    protected const PREF_CIV4 = 'juzgado municipal - civil 004 soledad';

    protected const BASE = 'https://publicacionesprocesales.ramajudicial.gov.co';

    protected Organizacion $org;

    protected User $admin;

    private int $entradaEstado = 7000;

    protected function prepararEscenarioEstados(): void
    {
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
        config(['fuentes.portal.pausa_ms' => 0, 'fuentes.portal.reintento_ms' => 0, 'fuentes.portal.reintentos' => 0]);
    }

    /** Sigue el radicado y crea su instancia (cod_despacho = 12 primeros dígitos, o con $sufijo al final). */
    protected function instanciaSeguida(string $radicado, ?string $despacho, array $extra = [], string $sufijo = ''): Instancia
    {
        $seg = $this->seguir($this->org, $this->admin, $radicado);

        return $this->instanciaDe($seg->caso_id, $radicado, $despacho, $extra, $sufijo);
    }

    protected function instanciaDe(int $casoId, string $radicado, ?string $despacho, array $extra = [], string $sufijo = ''): Instancia
    {
        return Instancia::create([
            'caso_id' => $casoId, 'radicado' => $radicado,
            'cod_despacho' => $sufijo === '' ? substr($radicado, 0, 12) : substr($radicado, 0, 12 - strlen($sufijo)).$sufijo, 'despacho_nombre' => $despacho,
        ] + $extra);
    }

    protected function despachoPortal(string $nombre, ?string $prefijo, array $extra = []): DespachoPortal
    {
        return DespachoPortal::create(['despacho_nombre' => $nombre, 'prefijo_portal' => $prefijo, 'origen' => 'aprendido'] + $extra);
    }

    /** Publicación de un estado ya leído de su PDF. */
    protected function publicacionEstadoLeida(string $titulo, string $fecha = '2026-11-26', bool $incompleto = false): Publicacion
    {
        return Publicacion::create([
            'portal_file_entry_id' => ++$this->entradaEstado,
            'titulo' => $titulo, 'tipo' => 'estado', 'numero_estado' => '203',
            'fecha_fijacion' => $fecha, 'estado_incompleto' => $incompleto, 'estado_leido_at' => now(),
        ]);
    }

    protected function vincularCaso(Publicacion $p, int $casoId, ?int $instanciaId, string $asignacion): void
    {
        DB::table('caso_publicacion')->insert([
            'publicacion_id' => $p->id, 'caso_id' => $casoId, 'instancia_id' => $instanciaId,
            'asignacion' => $asignacion, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Texto de un estado de Justicia XXI como lo entrega pdfparser.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $filas  [radicado, 'DD/MM/AAAA', anotación]
     */
    protected static function lineasEstado(string $juzgado, string $numero, string $encabezadoFecha, array $filas, ?int $registros = null): array
    {
        $lineas = [
            'REPUBLICA DE COLOMBIA - RAMA JUDICIAL DEL PODER',
            'PÚBLICO',
            $juzgado,
            "Estado No. {$numero} De {$encabezadoFecha}",
            'Número de Registros: '.($registros ?? count($filas)),
            'Generado de forma automática por Justicia XXI.',
            'FIJACION ESTADOS',
            'Radicación Clase Demandante Demandado Fecha',
            'Auto',
            'Auto / Anotación',
        ];
        foreach ($filas as [$rad, $fecha, $anotacion]) {
            $lineas[] = "{$rad} Procesos";
            $lineas[] = 'Ejecutivos';
            $lineas[] = 'Ana Ficticia';
            $lineas[] = 'Pedro Inventado';
            $lineas[] = "{$fecha} {$anotacion}";
        }

        return $lineas;
    }

    /** PDF mínimo (Helvetica, WinAnsi) con una línea de texto por renglón. */
    protected static function pdf(array $lineas): string
    {
        $esc = fn (string $t) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], mb_convert_encoding($t, 'Windows-1252', 'UTF-8'));
        $contenido = "BT /F1 9 Tf 40 800 Td 11 TL\n";
        foreach ($lineas as $i => $l) {
            $contenido .= ($i === 0 ? '' : 'T* ').'('.$esc($l).") Tj\n";
        }
        $contenido .= 'ET';
        $objetos = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Length '.strlen($contenido)." >>\nstream\n{$contenido}\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $i => $o) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$o}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objetos) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }

        return $pdf.'trailer << /Size '.(count($objetos) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /**
     * HTML de una búsqueda del portal con estos resultados.
     *
     * @param  list<array{0: int, 1: string}>  $resultados  [fileEntryId, título]
     */
    protected static function htmlBusqueda(array $resultados): string
    {
        if ($resultados === []) {
            return '<!DOCTYPE html><html><body><div class="search-total-label">0 resultados</div><p>No se encontraron resultados.</p></body></html>';
        }
        $items = '';
        foreach ($resultados as [$id, $titulo]) {
            $url = self::BASE.'/c/document_library/find_file_entry?p_l_id=1234567&amp;fileEntryId='.$id;
            $items .= '<li class="list-group-item list-group-item-flex"><div class="autofit-col autofit-col-expand">'
                .'<h4 class="list-group-title text-truncate"><a href="'.$url.'">'.htmlspecialchars($titulo).'</a></h4>'
                .'<h6 class="text-default"><span>Por <strong>funcionario inventado</strong> el día <strong>26-nov-2026 07:05</strong></span></h6>'
                .'<h6 class="search-document-content text-default">Estado del día.</h6></div></li>';
        }

        return '<!DOCTYPE html><html><body><div class="search-total-label">'.count($resultados).' resultados</div>'
            .'<ul class="list-group">'.$items.'</ul></body></html>';
    }

    protected static function htmlVista(int $id): string
    {
        return '<!DOCTYPE html><html><body><a class="download" href="/documents/6098902/221653199/estado_'.$id.'.pdf/84227bfd-0000-1111-2222-333333333333?version=1.0">Descargar</a></body></html>';
    }
}
