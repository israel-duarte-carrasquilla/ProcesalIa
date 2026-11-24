<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Panel
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900">
                    <p class="text-lg">Bienvenido, {{ Auth::user()->name }}.</p>
                    @if (Auth::user()->organizacion)
                        <p class="mt-1 text-sm text-gray-600">Organización: {{ Auth::user()->organizacion->nombre }}</p>
                    @endif

                    <div class="mt-4 flex flex-wrap gap-4 text-sm">
                        @can('viewAny', \App\Models\Seguimiento::class)
                            <a class="underline" href="{{ route('casos.index') }}">Casos</a>
                        @endcan
                        @if (Auth::user()->rol === \App\Enums\Rol::AdminOrganizacion)
                            <a class="underline" href="{{ route('importacion.create') }}">Importar casos</a>
                        @endif
                        @if (Auth::user()->rol === \App\Enums\Rol::Superadmin)
                            <a class="underline" href="{{ route('plataforma.organizaciones.index') }}">Organizaciones</a>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
