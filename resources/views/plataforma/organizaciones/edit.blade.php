@php
    $campo = fn (string $nombre) => old($nombre, $organizacion->getAttribute($nombre) instanceof \BackedEnum ? $organizacion->getAttribute($nombre)->value : $organizacion->getAttribute($nombre));
@endphp
<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Editar organización</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8">
            @if (session('status'))
                <p class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
            @endif

            <a href="{{ route('plataforma.organizaciones.index') }}" class="underline text-sm">Volver a organizaciones</a>

            <form method="POST" action="{{ route('plataforma.organizaciones.update', $organizacion) }}" class="mt-4 space-y-6">
                @csrf
                @method('PUT')

                <section class="bg-white shadow-sm sm:rounded-lg p-6">
                    <h3 class="font-semibold text-lg text-gray-800">Organización</h3>

                    <div class="mt-4">
                        <x-input-label for="nombre" value="Nombre de la organización" />
                        <x-text-input id="nombre" class="block mt-1 w-full" type="text" name="nombre" :value="$campo('nombre')" required maxlength="255" autofocus />
                        <x-input-error :messages="$errors->get('nombre')" class="mt-2" />
                    </div>
                </section>

                <section class="bg-white shadow-sm sm:rounded-lg p-6">
                    <h3 class="font-semibold text-lg text-gray-800">Datos de facturación</h3>

                    <h4 class="mt-4 font-medium text-gray-700">Obligatorios</h4>

                    <div class="mt-2">
                        <x-input-label for="facturacion_nombre" value="Nombres y apellidos o razón social" />
                        <x-text-input id="facturacion_nombre" class="block mt-1 w-full" type="text" name="facturacion_nombre" :value="$campo('facturacion_nombre')" required maxlength="255" />
                        <x-input-error :messages="$errors->get('facturacion_nombre')" class="mt-2" />
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="tipo_identificacion" value="Tipo de identificación" />
                            <select id="tipo_identificacion" name="tipo_identificacion" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm" required>
                                <option value="">Seleccione…</option>
                                @foreach ($tipos as $tipo)
                                    <option value="{{ $tipo->value }}" @selected($campo('tipo_identificacion') === $tipo->value)>{{ $tipo->etiqueta() }}</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('tipo_identificacion')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="numero_identificacion" value="Número de identificación" />
                            <x-text-input id="numero_identificacion" class="block mt-1 w-full" type="text" name="numero_identificacion" :value="$campo('numero_identificacion')" required maxlength="30" />
                            <p class="mt-1 text-xs text-gray-500">NIT con dígito de verificación opcional, p. ej. 900.123.456-8.</p>
                            <x-input-error :messages="$errors->get('numero_identificacion')" class="mt-2" />
                        </div>
                    </div>

                    <div class="mt-4">
                        <x-input-label for="correo_facturacion" value="Correo de facturación (donde llega la factura electrónica)" />
                        <x-text-input id="correo_facturacion" class="block mt-1 w-full" type="email" name="correo_facturacion" :value="$campo('correo_facturacion')" required maxlength="255" />
                        <x-input-error :messages="$errors->get('correo_facturacion')" class="mt-2" />
                    </div>

                    <h4 class="mt-6 font-medium text-gray-700">Opcionales</h4>

                    <div class="mt-2">
                        <x-input-label for="facturacion_direccion" value="Dirección" />
                        <x-text-input id="facturacion_direccion" class="block mt-1 w-full" type="text" name="facturacion_direccion" :value="$campo('facturacion_direccion')" maxlength="255" />
                        <x-input-error :messages="$errors->get('facturacion_direccion')" class="mt-2" />
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="facturacion_ciudad" value="Ciudad" />
                            <x-text-input id="facturacion_ciudad" class="block mt-1 w-full" type="text" name="facturacion_ciudad" :value="$campo('facturacion_ciudad')" maxlength="100" />
                            <x-input-error :messages="$errors->get('facturacion_ciudad')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="facturacion_telefono" value="Teléfono" />
                            <x-text-input id="facturacion_telefono" class="block mt-1 w-full" type="tel" name="facturacion_telefono" :value="$campo('facturacion_telefono')" maxlength="30" />
                            <x-input-error :messages="$errors->get('facturacion_telefono')" class="mt-2" />
                        </div>
                    </div>

                    <h5 class="mt-6 text-sm font-medium text-gray-700">Persona que recibe las facturas</h5>

                    <div class="mt-2">
                        <x-input-label for="contacto_facturacion_nombre" value="Nombre" />
                        <x-text-input id="contacto_facturacion_nombre" class="block mt-1 w-full" type="text" name="contacto_facturacion_nombre" :value="$campo('contacto_facturacion_nombre')" maxlength="255" />
                        <x-input-error :messages="$errors->get('contacto_facturacion_nombre')" class="mt-2" />
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <x-input-label for="contacto_facturacion_telefono" value="Teléfono" />
                            <x-text-input id="contacto_facturacion_telefono" class="block mt-1 w-full" type="tel" name="contacto_facturacion_telefono" :value="$campo('contacto_facturacion_telefono')" maxlength="30" />
                            <x-input-error :messages="$errors->get('contacto_facturacion_telefono')" class="mt-2" />
                        </div>
                        <div>
                            <x-input-label for="contacto_facturacion_correo" value="Correo" />
                            <x-text-input id="contacto_facturacion_correo" class="block mt-1 w-full" type="email" name="contacto_facturacion_correo" :value="$campo('contacto_facturacion_correo')" maxlength="255" />
                            <x-input-error :messages="$errors->get('contacto_facturacion_correo')" class="mt-2" />
                        </div>
                    </div>
                </section>

                <div>
                    <x-primary-button>Guardar cambios</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
