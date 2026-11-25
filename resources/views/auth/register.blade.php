<x-guest-layout>
    <h1 class="text-lg font-semibold text-gray-900 mb-1">Registra tu empresa</h1>
    <p class="text-sm text-gray-600 mb-4">Crearás la cuenta de tu empresa y serás su administrador. Un integrante de ProcesalIA la aprobará antes de que puedas usarla.</p>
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
                            required autocomplete="new-password" />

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
