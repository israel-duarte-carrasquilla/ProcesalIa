<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Seguir un caso</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-xl mx-auto sm:px-6 lg:px-8 bg-white shadow-sm sm:rounded-lg p-6">
            <form method="POST" action="{{ route('casos.store') }}">
                @csrf
                <div>
                    <x-input-label for="radicado" value="Radicado (23 dígitos)" />
                    <x-text-input id="radicado" name="radicado" type="text" class="mt-1 block w-full" :value="old('radicado')" required autofocus />
                    <x-input-error :messages="$errors->get('radicado')" class="mt-2" />
                </div>
                <div class="mt-4">
                    <x-input-label for="alias" value="Alias (opcional)" />
                    <x-text-input id="alias" name="alias" type="text" class="mt-1 block w-full" :value="old('alias')" />
                    <x-input-error :messages="$errors->get('alias')" class="mt-2" />
                </div>
                <div class="mt-6">
                    <x-primary-button>Seguir caso</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
