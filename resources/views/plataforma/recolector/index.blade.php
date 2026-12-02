{{-- Estado del recolector (superadmin). Sin radicados, casos, partes ni organizaciones. --}}
@php($zona = config('app.display_timezone'))
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Estado del recolector</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @include('plataforma.recolector.fuentes', ['fuentes' => $fuentes, 'zona' => $zona])

            <section class="grid grid-cols-1 sm:grid-cols-2 gap-6">
                <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
                    <h3 class="font-semibold text-gray-800">Novedades</h3>
                    <p class="mt-2">Novedades pendientes: <strong>{{ $novedades['pendientes'] }}</strong></p>
                    <p class="{{ $novedades['agotadas'] > 0 ? 'text-red-700' : '' }}">Agotadas (sin más reintentos): <strong>{{ $novedades['agotadas'] }}</strong></p>
                </div>
                @include('plataforma.recolector.colas', ['colas' => $colas, 'lotesPendientes' => $lotesPendientes, 'zona' => $zona])
            </section>

            @include('plataforma.recolector.corridas', ['corridas' => $corridas, 'zona' => $zona])

            <section class="grid grid-cols-1 sm:grid-cols-2 gap-6">
                @include('plataforma.recolector.por-revisar', ['porRevisar' => $porRevisar])
                @include('plataforma.recolector.capacidad', ['capacidad' => $capacidad])
            </section>

            @include('plataforma.recolector.barrido', ['barrido' => $barrido, 'confirmacion' => $confirmacion, 'cargaInicialPendientes' => $cargaInicialPendientes, 'seguimientos' => $seguimientos, 'fallidos' => $fallidos, 'zona' => $zona])

            @include('plataforma.recolector.directorio', ['directorio' => $directorio, 'zona' => $zona])

            @include('plataforma.recolector.revisiones', ['revisiones' => $revisiones])
            @include('plataforma.recolector.incidentes', ['incidentes' => $incidentes, 'zona' => $zona])
        </div>
    </div>
</x-app-layout>
