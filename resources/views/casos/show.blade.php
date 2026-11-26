<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Caso {{ $seguimiento->caso->radicado_base }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <p class="text-sm text-green-700">{{ session('status') }}</p>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <p><strong>Alias:</strong> {{ $seguimiento->alias ?? '—' }}</p>
                <p><strong>En seguimiento desde:</strong> {{ $seguimiento->activo_desde->format('Y-m-d') }}</p>
                @php($zona = config('app.display_timezone'))
                @php($caso = $seguimiento->caso)
                <dl class="mt-2 text-sm space-y-0.5" data-fechas-caso>
                    <div>
                        <dt class="inline font-semibold">Última revisión:</dt>
                        <dd class="inline">
                            @if ($caso->ultima_revision_at)
                                {{ \App\Presentacion\FichaCaso::fechaHora($caso->ultima_revision_at, $zona) }}
                                <span class="text-gray-600">(@foreach (\App\Recoleccion\MonitorDisponibilidad::FUENTES as $fuente){{ \App\Recoleccion\MonitorDisponibilidad::nombre($fuente) }}: {{ \App\Presentacion\FichaCaso::fechaHora($caso->{'ultima_revision_'.$fuente.'_at'}, $zona) }}@if (! $loop->last) · @endif @endforeach)</span>
                            @else
                                Sin revisiones todavía
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="inline font-semibold">Última novedad:</dt>
                        <dd class="inline">{{ $caso->ultima_novedad_at ? \App\Presentacion\FichaCaso::fechaHora($caso->ultima_novedad_at, $zona) : 'Sin novedades todavía' }}</dd>
                    </div>
                    <div>
                        {{-- Por seguimiento: solo el de la organización actual. --}}
                        <dt class="inline font-semibold">Último aviso al cliente:</dt>
                        <dd class="inline">{{ $seguimiento->ultima_novedad_reportada_at ? \App\Presentacion\FichaCaso::fechaHora($seguimiento->ultima_novedad_reportada_at, $zona) : 'Sin avisos enviados todavía' }}</dd>
                    </div>
                </dl>
                <h3 class="mt-4 font-semibold">Radicados seguidos</h3>
                <ul class="list-disc ml-6">
                    @foreach ($radicados as $r)
                        <li>{{ $r }}</li>
                    @endforeach
                </ul>
            </div>

            @forelse ($instancias as $instancia)
                @include('casos.partials.instancia', ['instancia' => $instancia])
            @empty
                @if ($soloPortal)
                    <div class="bg-amber-50 border border-amber-200 sm:rounded-lg p-6 text-sm text-amber-900" data-aviso="solo-portal">
                        No encontrado en Consulta de Procesos (CPNU); se vigila solo en Publicaciones Procesales.
                    </div>
                @else
                    <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm text-gray-600">Aún sin información de instancias.</div>
                @endif
            @endforelse

            @if ($sinAsignar->isNotEmpty())
                <section class="bg-white shadow-sm sm:rounded-lg p-6">
                    <h3 class="font-semibold text-gray-800">Publicaciones sin asignar</h3>
                    <p class="text-sm text-gray-600">Publicaciones del portal que mencionan este caso pero no se pudieron asignar con certeza a una instancia. Por revisar.</p>
                    @include('casos.partials.publicaciones', ['publicaciones' => $sinAsignar])
                    @if ($sinAsignarTotal > $sinAsignar->count())
                        <a href="{{ route('casos.publicaciones.sin-asignar', $seguimiento) }}" class="mt-2 inline-block text-sm underline text-indigo-700">Ver todas ({{ $sinAsignarTotal }})</a>
                    @endif
                </section>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold">Asignados</h3>
                <ul class="list-disc ml-6">
                    @forelse ($seguimiento->asignados as $u)
                        <li>{{ $u->name }}</li>
                    @empty
                        <li>Sin asignaciones.</li>
                    @endforelse
                </ul>

                @can('asignar', $seguimiento)
                    <form method="POST" action="{{ route('casos.asignaciones.store', $seguimiento) }}" class="mt-4 flex gap-2 items-center">
                        @csrf
                        <select name="user_id" class="border-gray-300 rounded-md">
                            @foreach ($candidatos as $c)
                                <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->rol->value }})</option>
                            @endforeach
                        </select>
                        <x-primary-button>Asignar</x-primary-button>
                    </form>
                    <x-input-error :messages="$errors->get('user_id')" class="mt-2" />
                @endcan
            </div>
        </div>
    </div>
</x-app-layout>
