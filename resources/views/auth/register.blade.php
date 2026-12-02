<x-guest-layout>
    <h1 class="text-lg font-semibold text-gray-900 mb-1">Registra tu empresa</h1>
    <p class="text-sm text-gray-600 mb-4">Crearás la cuenta de tu empresa y serás su administrador. Tendrás que confirmar tu correo.</p>
    <form method="POST" action="{{ route('register') }}">
        @csrf

        <!-- Organización -->
        <div>
            <x-input-label for="organizacion" value="Nombre de la empresa" />
            <x-text-input id="organizacion" class="block mt-1 w-full" type="text" name="organizacion" :value="old('organizacion')" required autofocus />
            <x-input-error :messages="$errors->get('organizacion')" class="mt-2" />
        </div>

        <!-- Nombre del administrador -->
        <div class="mt-4">
            <x-input-label for="name" value="Tu nombre (administrador)" />
            <x-text-input id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <!-- Email Address -->
        <div class="mt-4">
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <!-- Password -->
        <div class="mt-4">
            <x-input-label for="password" :value="__('Password')" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="new-password" aria-describedby="ayuda-clave" />
            <x-ayuda-clave />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <!-- Confirm Password -->
        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="__('Confirm Password')" />

            <x-text-input id="password_confirmation" class="block mt-1 w-full"
                            type="password"
                            name="password_confirmation" required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <!-- Facturación (opcional) -->
        <fieldset class="mt-6 border-t border-gray-200 pt-4">
            <legend class="text-sm font-semibold text-gray-800">Datos de facturación <span class="font-normal text-gray-500">(opcional)</span></legend>
            <p class="mt-1 text-sm text-indigo-700">Si completas los datos de facturación, podrás usar ProcesalIA apenas confirmes tu correo.</p>
            <p class="mt-1 text-xs text-gray-500">Si los dejas en blanco, un integrante de ProcesalIA revisará y aprobará tu cuenta.</p>

            <div class="mt-3">
                <x-input-label for="facturacion_nombre" value="Nombres y apellidos o razón social" />
                <x-text-input id="facturacion_nombre" class="block mt-1 w-full" type="text" name="facturacion_nombre" :value="old('facturacion_nombre')" maxlength="255" />
                <p class="mt-1 text-xs text-gray-500">Si lo dejas en blanco, se usa el nombre de la empresa.</p>
                <x-input-error :messages="$errors->get('facturacion_nombre')" class="mt-2" />
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <x-input-label for="tipo_identificacion" value="Tipo de identificación" />
                    <select id="tipo_identificacion" name="tipo_identificacion" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm">
                        <option value="">Seleccione…</option>
                        @foreach (\App\Enums\TipoIdentificacion::cases() as $tipo)
                            <option value="{{ $tipo->value }}" @selected(old('tipo_identificacion') === $tipo->value)>{{ $tipo->etiqueta() }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('tipo_identificacion')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="numero_identificacion" value="Número de identificación" />
                    <x-text-input id="numero_identificacion" class="block mt-1 w-full" type="text" name="numero_identificacion" :value="old('numero_identificacion')" maxlength="30" />
                    <p class="mt-1 text-xs text-gray-500">NIT con dígito de verificación, p. ej. 900.123.456-8.</p>
                    <x-input-error :messages="$errors->get('numero_identificacion')" class="mt-2" />
                </div>
            </div>

            <div class="mt-4">
                <x-input-label for="correo_facturacion" value="Correo de facturación (donde llega la factura electrónica)" />
                <x-text-input id="correo_facturacion" class="block mt-1 w-full" type="email" name="correo_facturacion" :value="old('correo_facturacion')" maxlength="255" />
                <x-input-error :messages="$errors->get('correo_facturacion')" class="mt-2" />
            </div>
        </fieldset>

        <!-- Términos -->
        <div class="mt-4">
            <label class="inline-flex items-center text-sm text-gray-600">
                <input type="checkbox" name="acepta_terminos" value="1" class="rounded border-gray-300" @checked(old('acepta_terminos')) required>
                <span class="ms-2">Acepto los <a href="{{ route('terminos') }}" target="_blank" rel="noopener" class="underline text-indigo-700">términos y condiciones</a> y la <a href="{{ route('privacidad') }}" target="_blank" rel="noopener" class="underline text-indigo-700">política de tratamiento de datos</a> (versión {{ config('procesalia.terminos_version') }})</span>
            </label>
            <x-input-error :messages="$errors->get('acepta_terminos')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <a class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500" href="{{ route('login') }}">
                {{ __('Already registered?') }}
            </a>

            <x-primary-button class="ms-4">
                {{ __('Register') }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
