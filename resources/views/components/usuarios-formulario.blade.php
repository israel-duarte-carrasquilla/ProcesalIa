@props(['action', 'roles'])
<form method="POST" action="{{ $action }}">
    @csrf

    <div>
        <x-input-label for="name" value="Nombre" />
        <x-text-input id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required autofocus />
        <x-input-error :messages="$errors->get('name')" class="mt-2" />
    </div>

    <div class="mt-4">
        <x-input-label for="email" value="Correo" />
        <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required />
        <x-input-error :messages="$errors->get('email')" class="mt-2" />
    </div>

    <div class="mt-4">
        <x-input-label for="rol" value="Rol" />
        <select id="rol" name="rol" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm" required>
            @foreach ($roles as $valor => $etiqueta)
                <option value="{{ $valor }}" @selected(old('rol') === $valor)>{{ $etiqueta }}</option>
            @endforeach
        </select>
        <x-input-error :messages="$errors->get('rol')" class="mt-2" />
        <x-input-error :messages="$errors->get('organizacion')" class="mt-2" />
    </div>

    <p class="mt-4 text-sm text-gray-600">La persona recibirá un enlace para definir su propia contraseña.</p>

    <div class="mt-4">
        <x-primary-button>Enviar invitación</x-primary-button>
    </div>
</form>
