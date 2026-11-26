<?php

// User-Agent: el honesto de ProcesalIA (decisión 2026-11-25); FUENTES_USER_AGENT solo se cambia si
// la Rama Judicial lo bloquea.
return [
    'cpnu' => [
        'base' => env('CPNU_BASE', 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2'),
        'timeout_conexion' => 10,
        'timeout' => 25,
        // Pausa entre peticiones consecutivas, para no saturar la fuente (en producción, con 300 ms
        // CPNU respondió ráfagas de 403 en la primera carga).
        'pausa_ms' => (int) env('CPNU_PAUSA_MS', 1000),
        // Tras un 403/429 (límite de CPNU), minutos sin pedirle nada a CPNU en la recolección.
        'enfriamiento_min' => (int) env('CPNU_ENFRIAMIENTO_MIN', 15),
        // Segundos que un lote prioritario espera el canal de CPNU (CanalCpnu) antes de volver a la cola.
        'espera_canal_prioritaria' => 90,
        // Espera base del reintento; la k-ésima espera es base * 3^k (500 ms, 1500 ms).
        'reintento_ms' => 500,
        'reintentos' => 2,
        // Tope duro de páginas por consulta (protege de bucles por respuestas anómalas).
        'max_paginas' => 200,
        'user_agent' => env('FUENTES_USER_AGENT', 'ProcesalIA/1.0 (+https://procesalia.solutiontech.lat)'),
    ],

    'portal' => [
        'base' => env('PORTAL_BASE', 'https://publicacionesprocesales.ramajudicial.gov.co'),
        'timeout_conexion' => 10,
        // Una búsqueda por radicado responde en 1-2 s (una vez 26 s); las genéricas pueden pasar de 60 s.
        'timeout' => 45,
        'pausa_ms' => (int) env('PORTAL_PAUSA_MS', 500),
        'reintento_ms' => 500,
        'reintentos' => 2,
        // Resultados por página y tope duro de páginas por consulta.
        'delta' => 20,
        'max_paginas' => 50,
        'user_agent' => env('FUENTES_USER_AGENT', 'ProcesalIA/1.0 (+https://procesalia.solutiontech.lat)'),
    ],

    // Monitor de disponibilidad (procesalia:verificar-fuentes, cada minuto). Solo estas sondas abren
    // o cierran incidentes; las revisiones de la recolección no cuentan.
    'monitor' => [
        // Radicado que se busca en cada sonda. El valor por defecto es SINTÉTICO (año 1900, no existe):
        // la sonda solo exige una respuesta interpretable, aunque sea sin resultados.
        'radicado_control' => env('FUENTES_RADICADO_CONTROL', '11001310300119000000000'),
        // Tope por fuente en cada sonda, en segundos, sin reintentos.
        'timeout' => (int) env('FUENTES_SONDA_TIMEOUT', 20),
        // Caída confirmada con 5 fallos seguidos (uno por minuto); restablecimiento con 2 éxitos.
        'fallos_para_caida' => 5,
        'exitos_para_restablecer' => 2,
    ],

    'recoleccion' => [
        // Interruptor de todo lo PROGRAMADO del recolector (corridas de estados, confirmación continua,
        // verificación de las 09:00) y de la recolección completa al cerrar un incidente. Apagado por defecto: nada arranca solo al desplegar. La manual
        // `procesalia:recolectar {radicado}` funciona siempre.
        'activa' => (bool) env('RECOLECCION_ACTIVA', false),
        // Casos por trabajo de la cola (RecolectarLote).
        'lote' => (int) env('RECOLECCION_LOTE', 10),
        // Cola propia de los lotes (worker aparte, con --timeout=300), para no frenar el correo.
        'cola' => env('RECOLECCION_COLA', 'recoleccion'),
        // Lotes que pueden correr a la vez (puestos recoleccion-worker-slot-{n}); el resto espera.
        'max_workers' => (int) env('RECOLECCION_MAX_WORKERS', 1),
        // Tope por radicado y por corrida de consultas secundarias (primera carga de un caso con
        // mucho historial): documentos de actuaciones en CPNU y vistas del portal (url del PDF).
        // Lo que pasa del tope se completa en las corridas siguientes.
        'max_documentos_por_corrida' => (int) env('RECOLECCION_MAX_DOCUMENTOS', 20),
        'max_vistas_por_corrida' => (int) env('RECOLECCION_MAX_VISTAS', 20),
    ],

    // Corrida de estados por juzgado (Plan 2c): cola propia de DescargarEstadoDespacho, para no
    // esperar detrás de los lotes de recolección (worker procesalia-estados, docs/runbook.md §8).
    'estados' => [
        'cola' => env('ESTADOS_COLA', 'estados'),
    ],

    // Confirmación continua (procesalia:confirmar-casos, cada hora; docs/runbook.md §8.3). Casos por
    // hora = ceil(casos_activos / (horas × cada_dias)), con tope floor((3600 × 0,9 − canal usado por los
    // demás lotes la hora anterior) / segundos_por_caso) menos los casos de confirmación aún en cola.
    // segundos_por_caso (CPNU + portal) se mide de la duracion_ms de las últimas 24 h; este valor se
    // usa mientras no hay muestras. Con CPNU_PAUSA_MS=5000 un caso toma unos 20 s.
    'confirmacion' => [
        'segundos_por_caso' => (float) env('CONFIRMACION_SEGUNDOS_POR_CASO', 20),
        'horas_habil' => 24,
        // Días hábiles entre confirmaciones de CPNU de cada caso (1 = todos los días). Los autos nuevos
        // se siguen detectando el mismo día por los estados; 2 solo afecta lo que los estados no cubren.
        'cada_dias' => (int) env('CONFIRMACION_CADA_DIAS', 1),
        'horas_no_habil' => 20,
    ],

    'avisos' => [
        // Interruptor de los correos de caída/restablecimiento. Apagado: el monitor sigue
        // sondeando y abriendo/cerrando incidentes (historial), pero no envía ni marca avisos.
        'activos' => (bool) env('FUENTES_AVISOS_ACTIVOS', false),
        // Correos de caída/restablecimiento por minuto (tandas en la cola, por el límite del SMTP).
        'por_minuto' => (int) env('AVISOS_POR_MINUTO', 50),
    ],
];
