<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Invitar usuario</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-xl mx-auto sm:px-6 lg:px-8 bg-white shadow-sm sm:rounded-lg p-6">
            <x-usuarios-formulario :action="route('usuarios.store')" :roles="$roles" />
        </div>
    </div>
</x-app-layout>
