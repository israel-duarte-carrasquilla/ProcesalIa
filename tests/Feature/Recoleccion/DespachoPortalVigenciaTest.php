<?php

namespace Tests\Feature\Recoleccion;

use App\Models\DespachoPortal;
use Tests\TestCase;

/** Prefijo vencido: sin estado leído en los últimos 3 días hábiles antes del día (o nunca). */
class DespachoPortalVigenciaTest extends TestCase
{
    public function test_limite_son_tres_habiles_antes_saltando_fin_de_semana(): void
    {
        // Jueves 26/11/2026 → lunes 23; martes 01/12/2026 → miércoles 26/11 (sáb. y dom. no cuentan).
        $this->assertSame('2026-11-23', DespachoPortal::limiteVigencia('2026-11-26'));
        $this->assertSame('2026-11-26', DespachoPortal::limiteVigencia('2026-12-01'));
    }

    public function test_vencido_si_nunca_leyo_o_su_ultimo_estado_es_anterior_al_limite(): void
    {
        $limite = DespachoPortal::limiteVigencia('2026-11-26');

        $this->assertTrue((new DespachoPortal(['ultimo_estado_fecha' => null]))->prefijoVencido($limite));
        $this->assertTrue((new DespachoPortal(['ultimo_estado_fecha' => '2026-11-20']))->prefijoVencido($limite));
        $this->assertFalse((new DespachoPortal(['ultimo_estado_fecha' => '2026-11-23']))->prefijoVencido($limite));
        $this->assertFalse((new DespachoPortal(['ultimo_estado_fecha' => '2026-11-26']))->prefijoVencido($limite));
    }
}
