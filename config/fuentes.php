<?php

// User-Agent: el honesto de ProcesalIA (decisión 2026-11-25); FUENTES_USER_AGENT solo se cambia si
// la Rama Judicial lo bloquea.
return [
    'cpnu' => [
        'base' => env('CPNU_BASE', 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2'),
        'timeout_conexion' => 10,
        'timeout' => 25,
        // Pausa de partida entre peticiones (compartida por todos los workers), para no saturar la fuente
        // (en producción, con 300 ms CPNU respondió ráfagas de 403 en la primera carga).
        'pausa_ms' => (int) env('CPNU_PAUSA_MS', 5000),
        // Ritmo adaptativo (RitmoCpnu, Task 11): la pausa empieza en pausa_ms y baja 10 % por cada
        // ritmo_horas sin 403/429, hasta pausa_min_ms (nunca mayor que pausa_ms); con un 403/429 sube
        // de inmediato a max(actual × 2, pausa_ms), con tope de 20 s.
        'pausa_min_ms' => (int) env('CPNU_PAUSA_MIN_MS', 1500),
        'ritmo_horas' => (float) env('CPNU_RITMO_HORAS', 2),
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
        // Cola de los lotes solo de portal por radicado (Task 11, RecolectarLote::portal()): worker
        // propio (procesalia-portal), sin el canal de CPNU ni los puestos de recolección.
        'cola_portal' => env('PORTAL_COLA', 'portal'),
        // Cola del portal para la garantía de la mañana (08:00-09:50 hábil): casos sin revisión del
        // portal desde las 08:00. El mismo worker la atiende primero (--queue=portal-ventana,portal).
        'cola_portal_ventana' => env('PORTAL_VENTANA_COLA', 'portal-ventana'),
        // Lotes que pueden correr a la vez (puestos recoleccion-worker-slot-{n}); el resto espera.
        'max_workers' => (int) env('RECOLECCION_MAX_WORKERS', 1),
        // Tope por radicado y por corrida de consultas secundarias (primera carga de un caso con
        // mucho historial): documentos de actuaciones en CPNU y vistas del portal (url del PDF).
        // Lo que pasa del tope se completa en las corridas siguientes.
        'max_documentos_por_corrida' => (int) env('RECOLECCION_MAX_DOCUMENTOS', 20),
        'max_vistas_por_corrida' => (int) env('RECOLECCION_MAX_VISTAS', 20),
        // Cada cuántos días le toca a cada instancia la lectura nocturna de su página de actuaciones
        // (RevisionTardias, con la capacidad libre de la noche): ve las registradas tarde con fecha vieja.
        'dias_revision_tardias' => (int) env('RECOLECCION_DIAS_TARDIAS', 3),
    ],

    // Corrida de estados por juzgado (Plan 2c): cola propia de DescargarEstadoDespacho, para no
    // esperar detrás de los lotes de recolección (worker procesalia-estados, docs/runbook.md §8).
    // Texto de los estados leídos (publicaciones.estado_texto, comprimido): para sacar las filas de un
    // caso nuevo sin volver a descargar el PDF. Se conserva mientras esté ligado a un caso con seguimiento
    // activo (decisión del dueño); procesalia:purgar-textos-estado (04:00) borra el resto.
    // ESTADO_TEXTO_GUARDAR=false no lo guarda (la carga inicial descarga otra vez).
    'estados' => [
        'cola' => env('ESTADOS_COLA', 'estados'),
        'texto_guardar' => (bool) env('ESTADO_TEXTO_GUARDAR', true),
    ],

    // Carga inicial de un caso nuevo (Plan 2c, Task 10; docs/runbook.md §8.6): historial completo de CPNU
    // y de los estados del portal al registrarlo, en su propia cola (worker procesalia-carga-inicial), un
    // caso a la vez (tabla cargas_iniciales) y con prioridad menor que la prioritaria y la confirmación.
    // Pausa diaria 07:00-10:00 de Bogotá. CARGA_INICIAL_ACTIVA=false la apaga; RECOLECCION_ACTIVA=false
    // también, salvo los casos registrados uno a uno por el formulario. Por corrida: a lo sumo max_pdfs
    // PDFs y presupuesto_s segundos; el resto sigue en una continuación a los espera_continuacion_s.
    'carga_inicial' => [
        'activa' => (bool) env('CARGA_INICIAL_ACTIVA', true),
        'cola' => env('CARGA_INICIAL_COLA', 'carga_inicial'),
        'max_pdfs' => (int) env('CARGA_INICIAL_MAX_PDFS', 30),
        'presupuesto_s' => (int) env('CARGA_INICIAL_PRESUPUESTO_S', 100),
        'espera_continuacion_s' => (int) env('CARGA_INICIAL_ESPERA_S', 120),
        'horas_maximas' => 24,
    ],

    // Catálogo de despachos (Plan 2c, Task 8; docs/runbook.md §8.4). Una portada con menos despachos
    // que este mínimo (hoy trae unos 5.684) se toma como rota: no se importa ni se inactiva nada.
    // Tampoco si trae menos del 80 % de los despachos activos del portal que ya hay.
    // procesalia:generar-prefijos: juzgados por corrida, tope de búsquedas por corrida, hora límite
    // (Bogotá) de la corrida programada, y fallos seguidos tras los que un juzgado se reintenta solo
    // una vez por semana (en los reintentos se buscan solo los últimos 3 días hábiles).
    'catalogo' => [
        'minimo_despachos' => (int) env('CATALOGO_MINIMO_DESPACHOS', 1000),
        'proporcion_minima' => 0.8,
        'generar_prefijos_limite' => (int) env('GENERAR_PREFIJOS_LIMITE', 30),
        'generar_prefijos_max_busquedas' => (int) env('GENERAR_PREFIJOS_MAX_BUSQUEDAS', 300),
        'generar_prefijos_hasta' => env('GENERAR_PREFIJOS_HASTA', '06:50'),
        'generar_prefijos_fallos_max' => (int) env('GENERAR_PREFIJOS_FALLOS_MAX', 3),
    ],

    // Confirmación continua (procesalia:confirmar-casos, cada hora; docs/runbook.md §8.3): revisión ligera
    // de CPNU (Task 11) de TODOS los casos cada día. Casos por hora = ceil(casos_activos / horas), con tope
    // floor((3600 × 0,9 − canal usado por los demás lotes la hora anterior) / segundos_por_caso) menos los
    // casos de confirmación aún en cola. segundos_por_caso se mide de la duracion_ms de las revisiones
    // ligeras de las últimas 24 h; este valor se usa mientras no hay muestras (una petición: pausa + latencia).
    // CONFIRMACION_CADA_DIAS ya no existe (decisión del dueño: todos los casos todos los días).
    'confirmacion' => [
        'segundos_por_caso' => (float) env('CONFIRMACION_SEGUNDOS_POR_CASO', 6),
        'horas_habil' => 24,
        'horas_no_habil' => 20,
        // Horas de la noche (Bogotá) en que la capacidad libre de la hora lee la página de
        // actuaciones de los casos de turno (RevisionTardias): lotes de las 01:30 a las 05:30.
        // Todas del mismo día de Bogotá (sin cruzar la medianoche): el turno y "una vez por noche" van por fecha.
        'horas_tardias' => [1, 2, 3, 4, 5],
    ],

    'avisos' => [
        // Interruptor de los correos de caída/restablecimiento. Apagado: el monitor sigue
        // sondeando y abriendo/cerrando incidentes (historial), pero no envía ni marca avisos.
        'activos' => (bool) env('FUENTES_AVISOS_ACTIVOS', false),
        // Correos de caída/restablecimiento por minuto (tandas en la cola, por el límite del SMTP).
        'por_minuto' => (int) env('AVISOS_POR_MINUTO', 50),
    ],
];
