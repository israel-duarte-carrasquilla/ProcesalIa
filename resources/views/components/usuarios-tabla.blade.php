@props(['usuarios', 'ruta', 'roles' => null])
<div class="mt-4 bg-white shadow-sm sm:rounded-lg overflow-x-auto">
                <table class="min-w-full text-sm text-left">
                    <thead>
                        <tr class="border-b">
                            <th class="p-3">Nombre</th>
                            <th class="p-3">Correo</th>
                            <th class="p-3">Rol</th>
                            <th class="p-3">Estado</th>
                            <th class="p-3">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($usuarios as $u)
                            @php
                                $estado = ! $u->estaActivo() ? 'Desactivado' : ($u->invitacion_aceptada_at === null ? 'Invitación pendiente' : 'Activo');
                            @endphp
                            <tr class="border-b">
                                <td class="p-3">{{ $u->name }}</td>
                                <td class="p-3">{{ $u->email }}</td>
                                @if ($roles !== null)
                                <td class="p-3">
                                    <form method="POST" action="{{ $ruta('rol', $u) }}" class="flex gap-2 items-center">
                                        @csrf
                                        @method('PATCH')
                                        <select name="rol" class="border-gray-300 rounded-md shadow-sm text-sm" aria-label="Rol de {{ $u->name }}">
                                            @if ($u->rol === null)
                                                <option value="" selected disabled>— Sin rol —</option>
                                            @endif
                                            @foreach ($roles as $valor => $etiqueta)
                                                <option value="{{ $valor }}" @selected($u->rol?->value === $valor)>{{ $etiqueta }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="underline">Cambiar rol</button>
                                    </form>
                                </td>
                                @else
                                    <td class="p-3">{{ $u->rol?->etiqueta() ?? 'Sin rol' }}</td>
                                @endif
                                <td class="p-3">{{ $estado }}</td>
                                <td class="p-3">
                                    <div class="flex gap-3">
                                        @if ($estado === 'Invitación pendiente')
                                            <form method="POST" action="{{ $ruta('reenviar', $u) }}">
                                                @csrf
                                                <button type="submit" class="underline">Reenviar invitación</button>
                                            </form>
                                        @endif
                                        @if ($u->estaActivo())
                                            @if (! $u->is(auth()->user()))
                                                <form method="POST" action="{{ $ruta('desactivar', $u) }}">
                                                    @csrf
                                                    <button type="submit" class="underline">Desactivar</button>
                                                </form>
                                            @endif
                                        @else
                                            <form method="POST" action="{{ $ruta('reactivar', $u) }}">
                                                @csrf
                                                <button type="submit" class="underline">Reactivar</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-3 text-gray-500">Sin usuarios.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
