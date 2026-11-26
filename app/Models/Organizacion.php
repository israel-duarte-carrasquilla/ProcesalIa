<?php

namespace App\Models;

use App\Enums\EstadoOrganizacion;
use App\Enums\Rol;
use App\Enums\TipoIdentificacion;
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
        'origen',
        'terminos_version_aceptada',
        'terminos_aceptados_at',
        ...self::CAMPOS_FACTURACION,
    ];

    /** Datos de facturación editables por el superadministrador. */
    public const CAMPOS_FACTURACION = [
        'facturacion_nombre',
        'tipo_identificacion',
        'numero_identificacion',
        'correo_facturacion',
        'facturacion_direccion',
        'facturacion_ciudad',
        'facturacion_telefono',
        'contacto_facturacion_nombre',
        'contacto_facturacion_telefono',
        'contacto_facturacion_correo',
    ];

    protected $attributes = [
        'estado' => 'pendiente_aprobacion',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoOrganizacion::class,
            'tipo_identificacion' => TipoIdentificacion::class,
            'aprobada_at' => 'datetime',
            'terminos_aceptados_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Mientras no se defina otro, el nombre de facturación es el de la organización.
        static::creating(function (self $org) {
            if (blank($org->facturacion_nombre)) {
                $org->facturacion_nombre = $org->nombre;
            }
        });
    }

    /** Hay número pero no tipo: nit antiguo que no pasó la validación al migrar. */
    public function identificacionPorRevisar(): bool
    {
        return $this->tipo_identificacion === null && filled($this->numero_identificacion);
    }

    /** "NIT 900123456-8" si están todos los datos mínimos de facturación; null si falta alguno. */
    public function identificacionFacturacion(): ?string
    {
        foreach (['facturacion_nombre', 'tipo_identificacion', 'numero_identificacion', 'correo_facturacion'] as $minimo) {
            if (blank($this->getAttribute($minimo))) {
                return null;
            }
        }

        return $this->tipo_identificacion->value.' '.$this->numero_identificacion;
    }

    /**
     * Actualiza nombre y datos de facturación; audita solo los campos que cambian.
     *
     * @param  array<string, mixed>  $datos
     */
    public function actualizarDatos(array $datos, User $por): void
    {
        if ($por->rol !== Rol::Superadmin) {
            throw new AuthorizationException('Solo el superadministrador puede editar una organización.');
        }

        $campos = ['nombre', ...self::CAMPOS_FACTURACION];
        $datos = array_intersect_key($datos, array_flip($campos));

        DB::transaction(function () use ($datos, $por) {
            $this->fill($datos);
            $sucios = array_keys($this->getDirty());
            if ($sucios === []) {
                return;
            }

            $antes = [];
            foreach ($sucios as $c) {
                $antes[$c] = $this->serializar($this->getOriginal($c));
            }
            $this->save();
            $despues = [];
            foreach ($sucios as $c) {
                $despues[$c] = $this->serializar($this->getAttribute($c));
            }

            Auditar::registrar('organizacion.actualizada', $this, $antes, $despues, $por);
        });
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
