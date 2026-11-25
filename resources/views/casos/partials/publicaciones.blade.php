{{-- Lista de publicaciones del portal. Requiere $publicaciones (con pivot asignacion). --}}
@php($zona = config('app.display_timezone'))
<ul class="mt-1 text-sm divide-y divide-gray-100">
    @foreach ($publicaciones as $pub)
        <li class="py-1.5" data-publicacion="{{ $pub->id }}">
            <x-enlace-rama :url="$pub->url_pdf ?? $pub->url_vista">{{ $pub->titulo }}</x-enlace-rama>
            <span class="text-gray-500">
                @if ($pub->numero_estado) · Estado n.º {{ $pub->numero_estado }} @endif
                @if ($pub->fecha_fijacion) · fijación {{ \App\Presentacion\FichaCaso::fecha($pub->fecha_fijacion) }} @endif
                · subida {{ \App\Presentacion\FichaCaso::fechaHora($pub->subida_at, $zona) }}
            </span>
            @if ($pub->pivot->asignacion === 'por_revisar')
                <span class="ms-1 inline-block rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">Por revisar</span>
            @endif
        </li>
    @endforeach
</ul>
