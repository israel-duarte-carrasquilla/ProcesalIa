@props(['id' => 'ayuda-clave'])
{{-- Regla de Password::defaults (AppServiceProvider): mantener ambos textos alineados. --}}
<p id="{{ $id }}" {{ $attributes->merge(['class' => 'mt-1 text-sm text-gray-600']) }}>Mínimo 10 caracteres, con letras y números.</p>
