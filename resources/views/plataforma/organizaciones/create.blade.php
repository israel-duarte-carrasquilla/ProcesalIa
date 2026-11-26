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

                <fieldset class="mt-4">
                    <legend class="text-sm font-medium text-gray-700">Datos de facturación (opcionales; se pueden completar después)</legend>

                    <div class="mt-2 grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="tipo_identificacion" value="Tipo de identificación" />
                            <select id="tipo_identificacion" name="tipo_identificacion" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm">
                                <option value="">Sin definir</option>
                                @foreach (\App\Enums\TipoIdentificacion::cases() as $tipo)
                                    <option value="{{ $tipo->value }}" @selected(old('tipo_identificacion') === $tipo->value)>{{ $tipo->etiqueta() }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('tipo_identificacion')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="numero_identificacion" value="Número de identificación" />
                            <x-text-input id="numero_identificacion" class="block mt-1 w-full" type="text" name="numero_identificacion" :value="old('numero_identificacion')" maxlength="30" />
                            <x-input-error :messages="$errors->get('numero_identificacion')" class="mt-2" />
                        </div>
                    </div>

                    <div class="mt-4">
                        <x-input-label for="correo_facturacion" value="Correo de facturación" />
                        <x-text-input id="correo_facturacion" class="block mt-1 w-full" type="email" name="correo_facturacion" :value="old('correo_facturacion')" maxlength="255" />
                        <x-input-error :messages="$errors->get('correo_facturacion')" class="mt-2" />
                    </div>
                </fieldset>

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
