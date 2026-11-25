{{-- Una actuación de la línea de tiempo. Requiere $actuacion (con documentos y publicaciones). --}}
@php($F = \App\Presentacion\FichaCaso::class)
<li data-actuacion="{{ $actuacion->id }}" @if ($actuacion->es_fijacion_estado) data-tipo="fijacion-estado" @endif
    class="py-3 {{ $actuacion->es_fijacion_estado ? 'text-gray-400' : 'text-gray-800' }}">
    <div class="flex flex-wrap items-baseline gap-x-3">
        <span class="font-mono text-sm">{{ $F::fecha($actuacion->fecha_actuacion) }}</span>
        <span class="font-medium">{{ $actuacion->nombre }}</span>
    </div>
    @if ($actuacion->anotacion)
        <p class="text-sm mt-0.5">{{ $actuacion->anotacion }}</p>
    @endif
    <dl class="mt-1 flex flex-wrap gap-x-5 gap-y-1 text-sm">
        <div>
            <dt class="inline">Fijación:</dt>
            <dd class="inline">
                {{ $F::fecha($actuacion->fecha_fijacion) }}
                @if ($F::porConfirmar($actuacion->fecha_fijacion_origen))
                    <span class="ms-1 inline-block rounded bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">Por confirmar</span>
                @else
                    <span class="text-gray-500">({{ $F::origenFijacion($actuacion->fecha_fijacion_origen) }})</span>
                @endif
                @if ($actuacion->fecha_fijacion_ambigua)
                    <span class="ms-1 inline-block rounded bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Fecha dudosa</span>
                @endif
            </dd>
        </div>
        @if ($actuacion->numero_estado)
            <div><dt class="inline">Estado n.º</dt> <dd class="inline">{{ $actuacion->numero_estado }}</dd></div>
        @endif
        @if ($actuacion->termino_inicio || $actuacion->termino_fin)
            <div><dt class="inline">Término:</dt> <dd class="inline">{{ $F::termino($actuacion->termino_inicio, $actuacion->termino_fin) }}</dd></div>
        @endif
    </dl>
    @if ($actuacion->documentos->isNotEmpty() || $actuacion->publicaciones->isNotEmpty())
        <ul class="mt-1 ms-4 list-disc text-sm">
            @foreach ($actuacion->documentos as $doc)
                <li><x-enlace-rama :url="$doc->url_descarga">{{ $doc->nombre }}</x-enlace-rama> <span class="text-gray-500">· CPNU · {{ $F::confianza('seguro') }}</span></li>
            @endforeach
            @foreach ($actuacion->publicaciones as $pub)
                <li><x-enlace-rama :url="$pub->url_pdf ?? $pub->url_vista">{{ $pub->titulo }}</x-enlace-rama> <span class="text-gray-500">· Portal · {{ $F::confianza($pub->pivot->confianza) }}</span></li>
            @endforeach
        </ul>
    @endif
</li>
