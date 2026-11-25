{{-- Una instancia en la ficha: cabecera, partes, hasta 50 actuaciones y sus publicaciones. --}}
<section class="bg-white shadow-sm sm:rounded-lg p-6">
    @include('casos.partials.instancia-cabecera', ['instancia' => $instancia, 'revisiones' => $revisiones])

    <h4 class="mt-6 font-semibold text-gray-800">Actuaciones</h4>
    @if ($instancia->actuaciones->isEmpty())
        <p class="text-sm text-gray-500 mt-1">Aún sin actuaciones.</p>
    @else
        <ol class="divide-y divide-gray-100">
            @foreach ($instancia->actuaciones as $actuacion)
                @include('casos.partials.actuacion', ['actuacion' => $actuacion])
            @endforeach
        </ol>
        @if ($instancia->actuaciones_count > $instancia->actuaciones->count())
            <a href="{{ route('casos.instancias.show', [$seguimiento, $instancia]) }}" class="mt-2 inline-block text-sm underline text-indigo-700">Ver todas ({{ $instancia->actuaciones_count }})</a>
        @endif
    @endif

    @if ($instancia->publicaciones->isNotEmpty())
        <h4 class="mt-6 font-semibold text-gray-800">Publicaciones del portal</h4>
        @include('casos.partials.publicaciones', ['publicaciones' => $instancia->publicaciones])
        @if ($instancia->publicaciones_count > $instancia->publicaciones->count())
            <a href="{{ route('casos.instancias.show', [$seguimiento, $instancia]) }}#publicaciones" class="mt-2 inline-block text-sm underline text-indigo-700">Ver todas ({{ $instancia->publicaciones_count }})</a>
        @endif
    @endif
</section>
