{{-- Cabecera y partes de una instancia. Requiere $instancia (con sujetos) y $revisiones (fuente => Carbon UTC). --}}
@php($zona = config('app.display_timezone'))
<div>
    <h3 class="font-semibold text-lg text-gray-800">{{ $instancia->despacho_nombre ?? 'Despacho judicial sin nombre' }}</h3>
    <p class="text-sm text-gray-600">
        Radicado {{ $instancia->radicado }}
        @if ($instancia->ciudad) · {{ $instancia->ciudad }} @endif
    </p>
    <dl class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 text-sm">
        <div><dt class="inline font-medium">Ponente:</dt> <dd class="inline">{{ $instancia->ponente ?? '—' }}</dd></div>
        <div>
            <dt class="inline font-medium">Clase / tipo:</dt>
            <dd class="inline">{{ collect([$instancia->clase_proceso, $instancia->subclase_proceso, $instancia->tipo_proceso])->filter()->implode(' · ') ?: '—' }}</dd>
        </div>
        <div>
            <dt class="inline font-medium">Última revisión:</dt>
            <dd class="inline">
                @foreach (\App\Recoleccion\MonitorDisponibilidad::FUENTES as $fuente)
                    {{ \App\Recoleccion\MonitorDisponibilidad::nombre($fuente) }}: {{ \App\Presentacion\FichaCaso::fechaHora($revisiones[$fuente] ?? null, $zona) }}@if (! $loop->last) · @endif
                @endforeach
            </dd>
        </div>
    </dl>
    <div class="mt-2 flex flex-wrap gap-2">
        @if ($instancia->es_privado)
            <span class="inline-block rounded bg-gray-200 px-2 py-0.5 text-xs font-medium text-gray-800">Proceso privado en Consulta de Procesos: sus actuaciones no son públicas; se vigila en Publicaciones Procesales.</span>
        @endif
        @if ($instancia->solo_portal)
            <span class="inline-block rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900">Solo portal: la Consulta de Procesos no devuelve este proceso; se sigue por las publicaciones.</span>
        @endif
    </div>

    <h4 class="mt-4 font-semibold text-gray-800">Partes</h4>
    <ul class="mt-1 text-sm space-y-0.5">
        @forelse ($instancia->sujetos as $sujeto)
            <li>
                <span class="font-medium">{{ \App\Presentacion\FichaCaso::rol($sujeto->tipo_sujeto) }}:</span>
                {{ $sujeto->nombre }}
                @if ($sujeto->identificacion_fuente) <span class="text-gray-600">({{ $sujeto->identificacion_fuente }})</span> @endif
                @if ($sujeto->es_emplazado) <span class="text-gray-600">· emplazado</span> @endif
            </li>
        @empty
            <li class="text-gray-500">Sin partes registradas.</li>
        @endforelse
    </ul>
</div>
