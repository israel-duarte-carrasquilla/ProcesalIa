<?php

namespace App\Importacion;

use App\Acciones\SeguirCaso;
use App\Dominio\Radicado;
use App\Dominio\RadicadoInvalido;
use App\Enums\Rol;
use App\Models\Organizacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

class ImportadorCasos
{
    public function __construct(private readonly SeguirCaso $seguirCaso)
    {
    }

    /**
     * @param  list<array<string, mixed>>  $filas  claves: fila, grupo, radicado, juzgado_referencia, abogado_email (opcional)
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

            try {
                $this->seguirCaso->ejecutar($org, $por, $radicado, $asignar);
            } catch (Throwable $e) {
                report($e);
                $resultado->agregar([...$base, 'estado' => 'rechazada', 'motivo' => 'Error interno al importar esta fila; avise al administrador.']);

                continue;
            }

            $vistos[$completo] = true;
            $resultado->agregar([...$base, 'estado' => 'importada', 'aviso' => $aviso]);
        }

        return $resultado;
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
