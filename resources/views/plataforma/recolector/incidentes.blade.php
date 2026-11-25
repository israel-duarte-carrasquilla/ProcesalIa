{{-- Historial de caídas de las fuentes, paginado. --}}
@php($F = \App\Presentacion\FichaCaso::class)
@php($E = \App\Presentacion\EstadoRecolector::class)
<section class="bg-white shadow-sm sm:rounded-lg p-6 overflow-x-auto">
    <h3 class="font-semibold text-gray-800">Historial de caídas</h3>
    @if ($incidentes->isEmpty())
        <p class="mt-2 text-sm text-gray-500">Sin caídas registradas.</p>
    @else
        <table class="mt-2 min-w-full text-sm text-left">
            <thead>
                <tr class="border-b">
                    <th class="p-2">Fuente</th>
                    <th class="p-2">Inicio</th>
                    <th class="p-2">Fin</th>
                    <th class="p-2">Duración</th>
                    <th class="p-2">Avisados (caída)</th>
                    <th class="p-2">Avisados (restablecimiento)</th>
                    <th class="p-2">Último HTTP</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($incidentes as $inc)
                    <tr class="border-b" data-incidente="{{ $inc->id }}">
                        <td class="p-2">{{ \App\Recoleccion\MonitorDisponibilidad::nombre($inc->fuente) }}</td>
                        <td class="p-2">{{ $F::fechaHora($inc->inicio_at, $zona) }}</td>
                        <td class="p-2">{{ $F::fechaHora($inc->fin_at, $zona) }}</td>
                        <td class="p-2 {{ $inc->fin_at === null ? 'font-semibold text-red-700' : '' }}">{{ $E::duracion($inc->fin_at === null ? null : (int) $inc->duracion_segundos) }}</td>
                        <td class="p-2">{{ $inc->aviso_caida_at === null ? 'sin aviso' : $inc->usuarios_avisados }}</td>
                        <td class="p-2">
                            @if ($inc->restablecimiento_omitido)
                                omitido (volvió a caer)
                            @elseif ($inc->aviso_restablecimiento_at === null)
                                sin aviso
                            @else
                                {{ $inc->usuarios_avisados_restablecimiento }}
                            @endif
                        </td>
                        <td class="p-2 {{ $E::posibleBloqueo($inc->ultimo_http_status) ? 'font-semibold text-red-700' : '' }}">{{ $E::estadoHttp($inc->ultimo_http_status) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="mt-4">{{ $incidentes->links() }}</div>
    @endif
</section>
