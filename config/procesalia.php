<?php

return [
    'terminos_version' => '2026-11-24',

    // Destino de las solicitudes de información del formulario público.
    'correo_cotizaciones' => env('PROCESALIA_CORREO_COTIZACIONES', 'cotizaciones@solutiontech.lat'),

    // Datos del responsable del tratamiento (se usan en términos y política).
    // El dueño los completa una sola vez en .env.
    'empresa' => [
        'razon_social' => env('PROCESALIA_EMPRESA_RAZON_SOCIAL') ?: '[RAZÓN SOCIAL]',
        'nit' => env('PROCESALIA_EMPRESA_NIT') ?: '[NIT]',
        'direccion' => env('PROCESALIA_EMPRESA_DIRECCION') ?: '[DIRECCIÓN]',
        'ciudad' => env('PROCESALIA_EMPRESA_CIUDAD') ?: '[CIUDAD]',
        'telefono' => env('PROCESALIA_EMPRESA_TELEFONO') ?: '[TELÉFONO]',
        'correo' => env('PROCESALIA_EMPRESA_CORREO') ?: 'procesalia@solutiontech.lat',
    ],
];
