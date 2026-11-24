<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Crear organización</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-xl mx-auto sm:px-6 lg:px-8 bg-white shadow-sm sm:rounded-lg p-6">
            <form method="POST" action="{{ route('plataforma.organizaciones.store') }}">
                @csrf

                <div>
                    <x-input-label for="organizacion" value="Nombre de la organización" />
                    <x-text-input id="organizacion" class="block mt-1 w-full" type="text" name="organizacion" :value="old('organizacion')" required autofocus />
                    <x-input-error :messages="$errors->get('organizacion')" class="mt-2" />
                </div>

                <div class="mt-4">
                    <x-input-label for="nit" value="NIT (opcional)" />
                    <x-text-input id="nit" class="block mt-1 w-full" type="text" name="nit" :value="old('nit')" />
                    <x-input-error :messages="$errors->get('nit')" class="mt-2" />
                </div>

                <div class="mt-4">
                    <x-input-label for="name" value="Nombre del administrador" />
                    <x-text-input id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required />
                    <x-input-error :messages="$errors->get('name')" class="mt-2" />
                </div>

                <div class="mt-4">
                    <x-input-label for="email" value="Correo del administrador" />
                    <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required />
                    <x-input-error :messages="$errors->get('email')" class="mt-2" />
                </div>

                <p class="mt-4 text-sm text-gray-600">El administrador recibirá un enlace para definir su contraseña.</p>

                <div class="mt-4">
                    <x-primary-button>Crear organización</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
