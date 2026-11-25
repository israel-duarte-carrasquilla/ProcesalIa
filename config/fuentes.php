<?php

return [
    'cpnu' => [
        'base' => env('CPNU_BASE', 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2'),
        'timeout_conexion' => 10,
        'timeout' => 25,
        // Pausa entre peticiones consecutivas, para no saturar la fuente.
        'pausa_ms' => 300,
        // Espera base del reintento; la k-ésima espera es base * 3^k (500 ms, 1500 ms).
        'reintento_ms' => 500,
        'reintentos' => 2,
        // Tope duro de páginas por consulta (protege de bucles por respuestas anómalas).
        'max_paginas' => 200,
        'user_agent' => 'ProcesalIA/1.0 (+https://procesalia.solutiontech.lat)',
    ],

    'portal' => [
        'base' => env('PORTAL_BASE', 'https://publicacionesprocesales.ramajudicial.gov.co'),
        'timeout_conexion' => 10,
        // Una búsqueda por radicado responde en 1-2 s (una vez 26 s); las genéricas pueden pasar de 60 s.
        'timeout' => 45,
        'pausa_ms' => 300,
        'reintento_ms' => 500,
        'reintentos' => 2,
        // Resultados por página y tope duro de páginas por consulta.
        'delta' => 20,
        'max_paginas' => 50,
        'user_agent' => 'ProcesalIA/1.0 (+https://procesalia.solutiontech.lat)',
    ],
];
