<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Caso {{ $seguimiento->caso->radicado_base }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <a href="{{ route('casos.show', $seguimiento) }}" class="text-sm underline text-indigo-700">Volver a la ficha del caso</a>

            <section class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold text-gray-800">Publicaciones sin asignar ({{ $publicaciones->total() }})</h3>
                <p class="text-sm text-gray-600">Publicaciones del portal que mencionan este caso pero no se pudieron asignar con certeza a una instancia. Por revisar.</p>
                @if ($publicaciones->isEmpty())
                    <p class="mt-2 text-sm text-gray-500">No hay publicaciones sin asignar.</p>
                @else
                    @include('casos.partials.publicaciones', ['publicaciones' => $publicaciones])
                    <div class="mt-4">{{ $publicaciones->links() }}</div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
