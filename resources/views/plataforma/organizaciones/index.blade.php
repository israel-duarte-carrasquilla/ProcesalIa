<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Organizaciones</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            @if (session('status'))
                <p class="mb-4 text-sm text-green-700">{{ session('status') }}</p>
            @endif
            <x-input-error :messages="$errors->get('estado')" class="mb-4" />

            <a href="{{ route('plataforma.organizaciones.create') }}" class="underline text-sm">Crear organización</a>

            <div class="mt-4 bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <table class="min-w-full text-sm text-left">
                    <thead>
                        <tr class="border-b">
                            <th class="p-3">Nombre</th>
                            <th class="p-3">Origen</th>
                            <th class="p-3">Estado</th>
                            <th class="p-3">Usuarios activos</th>
                            <th class="p-3">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($organizaciones as $org)
                            <tr class="border-b">
                                <td class="p-3">
                                    {{ $org->nombre }}
                                    @if ($org->identificacionPorRevisar())
                                        <span class="block text-xs text-amber-700">Revisar identificación</span>
                                    @elseif ($id = $org->identificacionFacturacion())
                                        <span class="block text-xs text-gray-600">{{ $id }}</span>
                                    @else
                                        <span class="block text-xs text-amber-700">Sin datos de facturación</span>
                                    @endif
                                </td>
                                <td class="p-3">{{ $org->origen }}</td>
                                <td class="p-3">{{ $org->estado->value }}</td>
                                <td class="p-3">
                                    Usuarios activos: {{ $org->usuarios_activos_count }}
                                    <a href="{{ route('plataforma.organizaciones.usuarios.index', $org) }}" class="underline ms-2">Usuarios</a>
                                    @if ($org->usuarios_activos_count === 0)
                                        <span class="block text-xs text-amber-700">Sin usuarios: invita al primer administrador</span>
                                    @endif
                                </td>
                                <td class="p-3 flex gap-2">
                                    @foreach (['aprobar' => ['pendiente_aprobacion', 'suspendida'], 'rechazar' => ['pendiente_aprobacion'], 'suspender' => ['activa']] as $accion => $desde)
                                        @if (in_array($org->estado->value, $desde, true))
                                            <form method="POST" action="{{ route('plataforma.organizaciones.'.$accion, $org) }}">
                                                @csrf
                                                <button type="submit" class="underline">{{ ucfirst($accion) }}</button>
                                            </form>
                                        @endif
                                    @endforeach
                                    <a href="{{ route('plataforma.organizaciones.edit', $org) }}" class="underline">Editar</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-app-layout>
