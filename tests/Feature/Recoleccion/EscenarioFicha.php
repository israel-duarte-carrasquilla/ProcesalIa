<?php

namespace Tests\Feature\Recoleccion;

use App\Enums\Rol;
use App\Models\Actuacion;
use App\Models\Instancia;
use App\Models\Organizacion;
use App\Models\Publicacion;
use App\Models\Seguimiento;
use App\Models\User;

/** Escenario de la ficha: un caso con una terminación seguida y otra no. Datos sintéticos. */
trait EscenarioFicha
{
    protected const SEGUIDO = '05001310300120240000100';

    protected const NO_SEGUIDO = '05001310300120240000101';

    protected int $siguienteId = 1000;

    protected Organizacion $org;

    protected User $admin;

    protected Seguimiento $seg;

    protected Instancia $propia;

    protected Instancia $ajena;

    protected function prepararFicha(): void
    {
        $this->org = $this->organizacionActiva();
        $this->admin = $this->usuarioDe($this->org, Rol::AdminOrganizacion);
        $this->seg = $this->seguir($this->org, $this->admin, self::SEGUIDO);
        $this->propia = $this->instancia(self::SEGUIDO, '050013103001', 'JUZGADO PRIMERO CIVIL DEL CIRCUITO DE PRUEBA');
        $this->ajena = $this->instancia(self::NO_SEGUIDO, '050012203000', 'TRIBUNAL DE PRUEBA SALA AJENA');
    }

    protected function instancia(string $radicado, string $cod, string $despacho, array $extra = []): Instancia
    {
        return Instancia::create(array_merge([
            'caso_id' => $this->seg->caso_id,
            'radicado' => $radicado,
            'cod_despacho' => $cod,
            'despacho_nombre' => $despacho,
        ], $extra));
    }

    protected function actuacion(Instancia $i, array $datos = []): Actuacion
    {
        return Actuacion::create(array_merge([
            'instancia_id' => $i->id,
            'cpnu_id_reg_actuacion' => $this->siguienteId++,
            'fecha_actuacion' => '2026-05-18',
            'nombre' => 'Auto De Prueba',
            'fecha_fijacion_origen' => 'por_confirmar',
        ], $datos));
    }

    protected function publicacion(?Instancia $i, string $titulo, array $datos = [], ?int $casoId = null): Publicacion
    {
        $p = Publicacion::create(array_merge([
            'portal_file_entry_id' => $this->siguienteId++,
            'titulo' => $titulo,
            'tipo' => 'providencia',
            'subida_at' => '2026-05-18 14:17:00',
        ], $datos));
        $p->casos()->attach($casoId ?? $this->seg->caso_id, [
            'instancia_id' => $i?->id,
            'asignacion' => $i === null ? 'por_revisar' : 'automatica',
        ]);

        return $p;
    }

    protected function ver(?User $u = null)
    {
        return $this->actingAs($u ?? $this->admin)->get('/casos/'.$this->seg->id);
    }

}
