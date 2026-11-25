<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Usuarios de plataforma</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if (session('status'))
                <p class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
            @endif
            <x-input-error :messages="$errors->get('usuario')" class="mb-4" />

            <x-usuarios-tabla :usuarios="$usuarios"
                :ruta="fn ($accion, $u) => route('plataforma.usuarios.'.$accion, $u->id)" />

            <div class="mt-6 max-w-xl bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold mb-4">Invitar usuario de plataforma</h3>
                <x-usuarios-formulario :action="route('plataforma.usuarios.store')" :roles="$roles" />
            </div>
        </div>
    </div>
</x-app-layout>
