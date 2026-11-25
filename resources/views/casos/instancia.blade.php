<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Caso {{ $seguimiento->caso->radicado_base }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <a href="{{ route('casos.show', $seguimiento) }}" class="text-sm underline text-indigo-700">Volver a la ficha del caso</a>

            <section class="bg-white shadow-sm sm:rounded-lg p-6">
                @include('casos.partials.instancia-cabecera', ['instancia' => $instancia, 'revisiones' => $revisiones])

                <h4 class="mt-6 font-semibold text-gray-800">Actuaciones ({{ $instancia->actuaciones_count }})</h4>
                <ol class="divide-y divide-gray-100">
                    @forelse ($actuaciones as $actuacion)
                        @include('casos.partials.actuacion', ['actuacion' => $actuacion])
                    @empty
                        <li class="py-3 text-sm text-gray-500">Aún sin actuaciones.</li>
                    @endforelse
                </ol>
                <div class="mt-4">{{ $actuaciones->links() }}</div>
            </section>

            <section id="publicaciones" class="bg-white shadow-sm sm:rounded-lg p-6">
                <h4 class="font-semibold text-gray-800">Publicaciones del portal ({{ $publicaciones->total() }})</h4>
                @if ($publicaciones->isEmpty())
                    <p class="mt-1 text-sm text-gray-500">Sin publicaciones asignadas a esta instancia.</p>
                @else
                    @include('casos.partials.publicaciones', ['publicaciones' => $publicaciones])
                    <div class="mt-4">{{ $publicaciones->fragment('publicaciones')->links() }}</div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
