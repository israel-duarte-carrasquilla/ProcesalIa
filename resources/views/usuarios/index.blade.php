<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Usuarios</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if (session('status'))
                <p class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
            @endif
            <x-input-error :messages="$errors->get('usuario')" class="mb-4" />
            <x-input-error :messages="$errors->get('rol')" class="mb-4" />

            <a href="{{ route('usuarios.create') }}" class="underline text-sm">Invitar usuario</a>

            <x-usuarios-tabla :usuarios="$usuarios" :roles="$roles" :ruta="fn ($accion, $u) => route('usuarios.'.$accion, $u->id)" />
        </div>
    </div>
</x-app-layout>
