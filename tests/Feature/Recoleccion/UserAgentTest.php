<?php

namespace Tests\Feature\Recoleccion;

use Tests\TestCase;

/** User-Agent honesto de ProcesalIA (decisión 2026-11-25), configurable con FUENTES_USER_AGENT. */
class UserAgentTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('FUENTES_USER_AGENT');
        unset($_ENV['FUENTES_USER_AGENT'], $_SERVER['FUENTES_USER_AGENT']);
        parent::tearDown();
    }

    public function test_por_defecto_es_el_user_agent_honesto_de_procesalia(): void
    {
        $cfg = require config_path('fuentes.php');

        $this->assertSame('ProcesalIA/1.0 (+https://procesalia.solutiontech.lat)', $cfg['cpnu']['user_agent']);
        $this->assertSame($cfg['cpnu']['user_agent'], $cfg['portal']['user_agent']);
    }

    public function test_se_configura_con_fuentes_user_agent_para_ambas_fuentes(): void
    {
        putenv('FUENTES_USER_AGENT=ProcesalIA/2.0 (+https://ejemplo.test)');
        $_ENV['FUENTES_USER_AGENT'] = $_SERVER['FUENTES_USER_AGENT'] = 'ProcesalIA/2.0 (+https://ejemplo.test)';

        $cfg = require config_path('fuentes.php');

        $this->assertSame('ProcesalIA/2.0 (+https://ejemplo.test)', $cfg['cpnu']['user_agent']);
        $this->assertSame('ProcesalIA/2.0 (+https://ejemplo.test)', $cfg['portal']['user_agent']);
    }
}
