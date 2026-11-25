{{-- Revisiones de las últimas 24 h: solo conteos por fuente × resultado × tipo de error. --}}
<section class="bg-white shadow-sm sm:rounded-lg p-6">
    <h3 class="font-semibold text-gray-800">Revisiones de las últimas 24 horas</h3>
    @if ($revisiones->isEmpty())
        <p class="mt-2 text-sm text-gray-500">Sin revisiones en las últimas 24 horas.</p>
    @else
        <table class="mt-2 min-w-full text-sm text-left">
            <thead>
                <tr class="border-b">
                    <th class="p-2">Fuente</th>
                    <th class="p-2">Resultado</th>
                    <th class="p-2">Tipo de error</th>
                    <th class="p-2 text-right">Revisiones</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($revisiones as $fila)
                    <tr class="border-b">
                        <td class="p-2">{{ \App\Recoleccion\MonitorDisponibilidad::nombre($fila->fuente) }}</td>
                        <td class="p-2">{{ \App\Presentacion\EstadoRecolector::resultado($fila->resultado) }}</td>
                        <td class="p-2">{{ $fila->error_tipo ?? '—' }}</td>
                        <td class="p-2 text-right">{{ $fila->total }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</section>
