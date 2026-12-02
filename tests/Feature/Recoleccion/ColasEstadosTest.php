<?php

namespace Tests\Feature\Recoleccion;

use App\Jobs\RecolectarLote;
use App\Recoleccion\ColasEstados;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Envíos sin duplicados de la corrida de estados. */
class ColasEstadosTest extends TestCase
{
    // porRadicado consulta las revisiones de CPNU del día (fix C1).
    use RefreshDatabase;

    public function test_prioritaria_deduplica_por_estado_y_caso(): void
    {
        Queue::fake();

        $this->assertSame([1, 2], ColasEstados::prioritaria([2, 1, 1], 10));
        $this->assertSame([], ColasEstados::prioritaria([1, 2], 10));
        $this->assertSame([1], ColasEstados::prioritaria([1], 11)); // otro estado

        Queue::assertPushed(RecolectarLote::class, 2);
        Queue::assertPushedOn('prioritaria', RecolectarLote::class);
    }

    public function test_si_el_envio_falla_no_queda_la_clave_y_el_siguiente_intento_encola(): void
    {
        $original = app(Dispatcher::class);
        $this->mock(Dispatcher::class, fn ($m) => $m->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('cola caída')));
        try {
            ColasEstados::porRadicado([5]);
            $this->fail('Debió propagar la falla');
        } catch (RuntimeException) {
        }
        $this->app->instance(Dispatcher::class, $original);
        Queue::fake();

        $this->assertSame([5], ColasEstados::porRadicado([5]));
        Queue::assertPushedOn('recoleccion', RecolectarLote::class, fn (RecolectarLote $j) => $j->casoIds === [5]);
    }

    public function test_por_radicado_no_reencola_un_caso_con_lote_pendiente_hasta_que_ese_lote_lo_hace(): void
    {
        Queue::fake();

        $this->assertSame([5, 6], ColasEstados::porRadicado([5, 6]));
        $this->assertSame([], ColasEstados::porRadicado([5, 6])); // la corrida siguiente: aún en cola

        // Task 11: un lote de CPNU y otro del portal (cola portal); se sueltan los dos.
        $lotes = Queue::pushed(RecolectarLote::class);
        $this->assertSame([RecolectarLote::POR_RADICADO, RecolectarLote::PORTAL], $lotes->map(fn (RecolectarLote $l) => $l->proposito)->values()->all());
        $lotes->each(fn (RecolectarLote $l) => $l->hecho(5)); // los lotes revisaron el caso 5

        $this->assertSame([5], ColasEstados::porRadicado([5, 6]));
    }
}
