<?php

namespace App\Importacion;

use App\Acciones\SeguirCaso;
use App\Dominio\Despachos\CodigoDespacho;
use App\Dominio\Radicado;
use App\Dominio\RadicadoInvalido;
use App\Jobs\CargaInicialCaso;
use App\Models\CatalogoDespacho;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportadorCasos
{
    public function __construct(private readonly SeguirCaso $seguirCaso) {}

    /**
     * @param  list<array<string, mixed>>  $filas  claves: fila, grupo, radicado, juzgado_referencia, abogado_email (opcional),
     *                                             codigo_despacho (opcional: juzgado actual confirmado, Task 9)
     */
    public function importar(Organizacion $org, User $por, array $filas): ResultadoImportacion
    {
        $resultado = new ResultadoImportacion;

        // Radicados completos válidos del archivo y ya seguidos por la organización.
        $seguidos = DB::table('seguimiento_radicados')
            ->join('seguimientos', 'seguimientos.id', '=', 'seguimiento_radicados.seguimiento_id')
            ->where('seguimientos.organizacion_id', $org->id)
            ->pluck('seguimiento_radicados.radicado')->all();

        $analizadas = [];
        $delArchivo = [];
        foreach ($filas as $i => $fila) {
            try {
                $analizadas[$i] = Radicado::desdeTexto((string) ($fila['radicado'] ?? ''));
                $delArchivo[] = $analizadas[$i]->completo();
            } catch (RadicadoInvalido $e) {
                $analizadas[$i] = $e->getMessage();
            }
        }

        // Códigos de juzgado del archivo que existen en el catálogo activo (una consulta).
        $codigos = array_values(array_unique(array_filter(array_map(
            fn ($f) => CodigoDespacho::normalizar(isset($f['codigo_despacho']) ? (string) $f['codigo_despacho'] : null, rellenar: true),
            $filas,
        ))));
        $activos = $codigos === [] ? [] : array_fill_keys(
            CatalogoDespacho::where('activo', true)->whereIn('codigo', $codigos)->pluck('codigo')->map(fn ($c) => (string) $c)->all(), true);

        // Carga inicial de los casos nuevos: en bloque al final, sin duplicados, un caso a la vez (Task 10).
        $cargas = $this->seguirCaso->recogerCargasIniciales(fn () => $this->filas($org, $por, $filas, $analizadas, $activos, $seguidos, $delArchivo, $resultado));
        CargaInicialCaso::solicitar($cargas);

        return $resultado;
    }

    /**
     * @param  array<int, Radicado|string>  $analizadas
     * @param  array<string, true>  $activos
     * @param  list<string>  $seguidos
     * @param  list<string>  $delArchivo
     */
    private function filas(Organizacion $org, User $por, array $filas, array $analizadas, array $activos, array $seguidos, array $delArchivo, ResultadoImportacion $resultado): void
    {
        $vistos = array_fill_keys($seguidos, true);
        // Conjunto de todos los radicados completos conocidos (archivo + ya seguidos), calculado una sola vez.
        $conocidos = array_fill_keys(array_merge($delArchivo, $seguidos), true);
        foreach ($filas as $i => $fila) {
            $base = [
                'fila' => $fila['fila'] ?? $i + 1,
                'grupo' => $fila['grupo'] ?? '',
                'radicado' => (string) ($fila['radicado'] ?? ''),
                'juzgado_referencia' => $fila['juzgado_referencia'] ?? '',
                'estado' => '',
                'motivo' => null,
                'sugerencia' => null,
                'aviso' => null,
            ];

            $radicado = $analizadas[$i];
            if (is_string($radicado)) {
                $resultado->agregar([...$base, 'estado' => 'rechazada', 'motivo' => $radicado]);

                continue;
            }

            $completo = $radicado->completo();
            if (isset($vistos[$completo])) {
                $resultado->agregar([...$base, 'estado' => 'repetida', 'motivo' => 'Ya estaba en el archivo o ya se sigue.']);

                continue;
            }

            // El candidato nunca coincide consigo mismo: el esperado es '0'.substr(candidato, 0, 22), distinto de él.
            $esperado = '0'.substr($completo, 0, 22);
            $sugerido = isset($conocidos[$esperado]) && $esperado !== $completo
                ? Radicado::esProbableErrorDeCopia($completo, [$esperado])
                : null;
            if ($sugerido !== null) {
                $vistos[$completo] = true;
                $resultado->agregar([...$base, 'estado' => 'revisar', 'sugerencia' => $sugerido,
                    'motivo' => 'Parece un error de copia del radicado '.$sugerido.'.']);

                continue;
            }

            [$asignar, $aviso] = $this->asignado($org, $fila['abogado_email'] ?? null);
            [$codigo, $avisoCodigo] = $this->juzgado($fila['codigo_despacho'] ?? null, $activos);
            $aviso = $aviso === null ? $avisoCodigo : ($avisoCodigo === null ? $aviso : $aviso.' '.$avisoCodigo);

            try {
                $this->seguirCaso->ejecutar($org, $por, $radicado, $asignar, null, $codigo);
            } catch (Throwable $e) {
                report($e);
                $resultado->agregar([...$base, 'estado' => 'rechazada', 'motivo' => 'Error interno al importar esta fila; avise al administrador.']);

                continue;
            }

            $vistos[$completo] = true;
            $resultado->agregar([...$base, 'estado' => 'importada', 'aviso' => $aviso]);
        }
    }

    /**
     * Juzgado actual de la columna opcional: el código (12 dígitos, o 11 si Excel quitó el cero) si
     * está en el catálogo activo; si no, ninguno y un aviso (el caso se importa igual).
     *
     * @param  array<string, true>  $activos
     * @return array{0: ?string, 1: ?string}
     */
    private function juzgado(mixed $valor, array $activos): array
    {
        $texto = is_string($valor) ? trim($valor) : '';
        if ($texto === '') {
            return [null, null];
        }
        $codigo = CodigoDespacho::normalizar($texto, rellenar: true);
        if ($codigo === null) {
            return [null, 'El código de juzgado "'.mb_substr($texto, 0, 20).'" no tiene 12 dígitos; se importó sin juzgado confirmado.'];
        }
        if (! isset($activos[$codigo])) {
            return [null, 'El código de juzgado '.$codigo.' no está en el catálogo de despachos activos; se importó sin juzgado confirmado.'];
        }

        return [$codigo, null];
    }

    /** @return array{0: list<int>, 1: ?string} */
    private function asignado(Organizacion $org, mixed $email): array
    {
        $email = is_string($email) ? mb_strtolower(trim($email)) : '';
        if ($email === '') {
            return [[], null];
        }

        $user = User::activos()->where('organizacion_id', $org->id)->where('email', $email)
            ->get()->first(fn (User $u) => $u->rol?->puedeSerAsignado());

        return $user === null
            ? [[], 'No se asignó: '.$email.' no es un usuario de la organización que pueda recibir casos.']
            : [[$user->id], null];
    }
}
