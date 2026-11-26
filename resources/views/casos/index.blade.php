@php($zona = config('app.display_timezone'))
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Casos</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if (session('status'))
                <p class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
            @endif

            @can('create', \App\Models\Seguimiento::class)
                <a href="{{ route('casos.create') }}" class="underline text-sm">Seguir un caso</a>
            @endcan

            <div class="mt-4 bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <table class="min-w-full text-sm text-left">
                    <thead>
                        <tr class="border-b">
                            <th class="p-3">Radicado base</th>
                            <th class="p-3">Alias</th>
                            <th class="p-3">Desde</th>
                            <th class="p-3">Última revisión</th>
                            <th class="p-3">Última novedad</th>
                            <th class="p-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($seguimientos as $s)
                            <tr class="border-b">
                                <td class="p-3">{{ $s->caso->radicado_base }}</td>
                                <td class="p-3">{{ $s->alias }}</td>
                                <td class="p-3">{{ $s->activo_desde->format('Y-m-d') }}</td>
                                <td class="p-3">{{ \App\Presentacion\FichaCaso::fechaHora($s->caso->ultima_revision_at, $zona) }}</td>
                                <td class="p-3">{{ \App\Presentacion\FichaCaso::fechaHora($s->caso->ultima_novedad_at, $zona) }}</td>
                                <td class="p-3"><a class="underline" href="{{ route('casos.show', $s) }}">Ver</a></td>
                            </tr>
                        @empty
                            <tr><td class="p-3" colspan="6">No hay casos para mostrar.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-4">{{ $seguimientos->links() }}</div>
        </div>
    </div>
</x-app-layout>
