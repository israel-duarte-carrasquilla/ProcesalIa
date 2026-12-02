<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Importar casos</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-xl mx-auto sm:px-6 lg:px-8 bg-white shadow-sm sm:rounded-lg p-6">
            <p class="text-sm text-gray-700">
                Suba un archivo CSV con una columna <strong>radicado</strong> (obligatoria) y, opcionalmente,
                <strong>juzgado</strong>, <strong>abogado_email</strong> y <strong>codigo_despacho</strong>
                (código de 12 dígitos del juzgado donde está hoy el proceso; si no está en nuestro catálogo, el
                caso se importa sin él). Si tiene el listado en Excel, use "Guardar como" y elija CSV.
                Tamaño máximo: 2 MB.
            </p>
            <form method="POST" action="{{ route('importacion.store') }}" enctype="multipart/form-data" class="mt-4">
                @csrf
                <x-input-label for="archivo" value="Archivo CSV" />
                <input id="archivo" name="archivo" type="file" accept=".csv,text/csv" class="mt-1 block w-full text-sm" required>
                <x-input-error :messages="$errors->get('archivo')" class="mt-2" />
                <div class="mt-6">
                    <x-primary-button>Importar</x-primary-button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
