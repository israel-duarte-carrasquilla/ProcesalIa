<?php

// Mensajes en español de la regla de contraseña (Password::defaults en AppServiceProvider).
// Las demás claves caen al inglés del framework (fallback_locale) hasta traducir lang/es completo.
return [
    'confirmed' => 'La confirmación de :attribute no coincide.',

    'min' => [
        'string' => ':Attribute debe tener al menos :min caracteres.',
    ],

    'password' => [
        'letters' => ':Attribute debe contener al menos una letra.',
        'mixed' => ':Attribute debe contener al menos una mayúscula y una minúscula.',
        'numbers' => ':Attribute debe contener al menos un número.',
        'symbols' => ':Attribute debe contener al menos un símbolo.',
        'uncompromised' => ':Attribute aparece en una filtración de datos. Elija otra.',
    ],

    'attributes' => [
        'password' => 'la contraseña',
        'current_password' => 'la contraseña actual',
    ],
];
