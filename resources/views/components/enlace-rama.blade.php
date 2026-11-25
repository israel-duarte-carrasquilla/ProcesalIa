{{-- Enlace saliente: solo https a *.ramajudicial.gov.co (App\Support\EnlaceRama); si no, texto plano. --}}
@props(['url' => null])
@php($seguro = \App\Support\EnlaceRama::seguro($url))
@if ($seguro !== null)<a href="{{ $seguro }}" target="_blank" rel="noopener noreferrer nofollow" class="underline text-indigo-700 hover:text-indigo-900">{{ $slot }}</a>@else<span>{{ $slot }}</span>@endif
