<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Caso {{ $seguimiento->caso->radicado_base }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <p class="text-sm text-green-700">{{ session('status') }}</p>
            @endif

            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <p><strong>Alias:</strong> {{ $seguimiento->alias ?? '—' }}</p>
                <p><strong>En seguimiento desde:</strong> {{ $seguimiento->activo_desde->format('Y-m-d') }}</p>
                <h3 class="mt-4 font-semibold">Radicados seguidos</h3>
                <ul class="list-disc ml-6">
                    @foreach ($radicados as $r)
                        <li>{{ $r }}</li>
                    @endforeach
                </ul>
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold">Instancias</h3>
                <ul class="list-disc ml-6">
                    @forelse ($instancias as $i)
                        <li>{{ $i->radicado }} {{ $i->despacho_nombre }}</li>
                    @empty
                        <li>Aún sin información de instancias.</li>
                    @endforelse
                </ul>
            </div>

            <div class="bg-white shadow-sm sm:rounded-lg p-6">
                <h3 class="font-semibold">Asignados</h3>
                <ul class="list-disc ml-6">
                    @forelse ($seguimiento->asignados as $u)
                        <li>{{ $u->name }}</li>
                    @empty
                        <li>Sin asignaciones.</li>
                    @endforelse
                </ul>

                @can('asignar', $seguimiento)
                    <form method="POST" action="{{ route('casos.asignaciones.store', $seguimiento) }}" class="mt-4 flex gap-2 items-center">
                        @csrf
                        <select name="user_id" class="border-gray-300 rounded-md">
                            @foreach ($candidatos as $c)
                                <option value="{{ $c->id }}">{{ $c->name }} ({{ $c->rol->value }})</option>
                            @endforeach
                        </select>
                        <x-primary-button>Asignar</x-primary-button>
                    </form>
                    <x-input-error :messages="$errors->get('user_id')" class="mt-2" />
                @endcan
            </div>
        </div>
    </div>
</x-app-layout>
