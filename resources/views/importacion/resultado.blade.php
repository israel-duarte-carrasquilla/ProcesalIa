<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Resultado de la importación</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <p class="text-sm text-gray-700">
                {{ $resultado->importadas() }} importadas, {{ $resultado->repetidas() }} repetidas,
                {{ $resultado->revisar() }} por revisar, {{ $resultado->rechazadas() }} rechazadas.
            </p>

            <div class="mt-4 bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <table class="min-w-full text-sm text-left">
                    <thead>
                        <tr class="border-b">
                            <th class="p-3">Fila</th>
                            <th class="p-3">Radicado</th>
                            <th class="p-3">Juzgado (referencia)</th>
                            <th class="p-3">Estado</th>
                            <th class="p-3">Detalle</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($resultado->filas() as $f)
                            <tr class="border-b">
                                <td class="p-3">{{ $f['fila'] }}</td>
                                <td class="p-3">{{ $f['radicado'] }}</td>
                                <td class="p-3">{{ $f['juzgado_referencia'] }}</td>
                                <td class="p-3">{{ $f['estado'] }}</td>
                                <td class="p-3">{{ $f['motivo'] ?? $f['aviso'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="p-3" colspan="5">El archivo no tiene filas.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4 flex gap-4 text-sm">
                <a href="{{ route('casos.index') }}" class="underline">Ver casos</a>
                <a href="{{ route('importacion.create') }}" class="underline">Importar otro archivo</a>
            </div>
        </div>
    </div>
</x-app-layout>
