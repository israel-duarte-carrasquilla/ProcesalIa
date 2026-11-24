<?php

namespace App\Models;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Support\Auditar;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use BackedEnum;
use DateTimeInterface;
use LogicException;

class Organizacion extends Model
{
    protected $table = 'organizaciones';

    protected $fillable = [
        'nombre',
        'nit',
        'origen',
        'terminos_version_aceptada',
        'terminos_aceptados_at',
        'correo_facturacion',
    ];

    protected $attributes = [
        'estado' => 'pendiente_aprobacion',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoOrganizacion::class,
            'aprobada_at' => 'datetime',
            'terminos_aceptados_at' => 'datetime',
        ];
    }

    public function usuarios(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function estaActiva(): bool
    {
        return $this->estado === EstadoOrganizacion::Activa;
    }

    public function aprobar(User $por): void
    {
        $this->cambiarEstado($por, EstadoOrganizacion::Activa, 'organizacion.aprobada', 'aprobar', [
            EstadoOrganizacion::PendienteAprobacion, EstadoOrganizacion::Suspendida,
        ], ['aprobada_por' => $por->id, 'aprobada_at' => now()]);
    }

    public function rechazar(User $por): void
    {
        $this->cambiarEstado($por, EstadoOrganizacion::Rechazada, 'organizacion.rechazada', 'rechazar', [
            EstadoOrganizacion::PendienteAprobacion,
        ]);
    }

    public function suspender(User $por): void
    {
        $this->cambiarEstado($por, EstadoOrganizacion::Suspendida, 'organizacion.suspendida', 'suspender', [
            EstadoOrganizacion::Activa,
        ]);
    }

    /**
     * @param  list<EstadoOrganizacion>  $desde
     */
    private function cambiarEstado(User $por, EstadoOrganizacion $nuevo, string $accion, string $verbo, array $desde, array $extra = []): void
    {
        if ($por->rol !== Rol::Superadmin) {
            throw new AuthorizationException('Solo el superadministrador puede cambiar el estado de una organización.');
        }

        if (! in_array($this->estado, $desde, true)) {
            throw new LogicException("No se puede {$verbo} una organización en estado {$this->estado?->value}.");
        }

        DB::transaction(function () use ($por, $nuevo, $accion, $extra) {
            $campos = ['estado', ...array_keys($extra)];
            $antes = [];
            foreach ($campos as $c) {
                $antes[$c] = $this->serializar($this->getAttribute($c));
            }

            $this->forceFill(['estado' => $nuevo] + $extra)->save();

            $despues = [];
            foreach ($campos as $c) {
                $despues[$c] = $this->serializar($this->getAttribute($c));
            }

            Auditar::registrar($accion, $this, $antes, $despues, $por);
        });
    }

    private function serializar(mixed $v): mixed
    {
        return match (true) {
            $v instanceof BackedEnum => $v->value,
            $v instanceof DateTimeInterface => $v->format('c'),
            default => $v,
        };
    }
}
