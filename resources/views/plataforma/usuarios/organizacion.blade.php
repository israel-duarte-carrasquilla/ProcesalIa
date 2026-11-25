<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Usuarios de {{ $organizacion->nombre }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if (session('status'))
                <p class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
            @endif
            <x-input-error :messages="$errors->get('usuario')" class="mb-4" />

            <a href="{{ route('plataforma.organizaciones.index') }}" class="underline text-sm">Volver a organizaciones</a>

            @if ($usuarios->isEmpty())
                <p class="mt-4 text-sm text-amber-700">Sin usuarios: invita al primer administrador.</p>
            @endif

            <x-usuarios-tabla :usuarios="$usuarios" :roles="$roles"
                :ruta="fn ($accion, $u) => route('plataforma.organizaciones.usuarios.'.$accion, [$organizacion, $u->id])" />

            <div class="mt-6 max-w-xl bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold mb-4">Invitar usuario</h3>
                <x-usuarios-formulario :action="route('plataforma.organizaciones.usuarios.store', $organizacion)" :roles="$roles" />
            </div>
        </div>
    </div>
</x-app-layout>
