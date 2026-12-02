{{-- Directorio de juzgados con casos seguidos: conteos por estado y los que hay que atender. Nombres de juzgados (públicos); nunca radicados ni casos por juzgado. --}}
@php($F = \App\Presentacion\FichaCaso::class)
@php($L = \App\Presentacion\LectorEstadosRecolector::class)
<section class="bg-white shadow-sm sm:rounded-lg p-6 text-sm overflow-x-auto">
    <h3 class="font-semibold text-gray-800">Directorio de juzgados (con casos seguidos)</h3>
    <dl class="mt-2 space-y-0.5">
        <div><dt class="inline">{{ $L::NOMBRES[$L::AL_DIA] }}:</dt> <dd class="inline">{{ $directorio['conteos'][$L::AL_DIA] }}</dd></div>
        <div><dt class="inline">Con prefijos alternos:</dt> <dd class="inline">{{ $directorio['alternos'] }}</dd></div>
        @foreach ([$L::SIN_PREFIJO, $L::SIN_PREFIJO_POSIBLE, $L::SIN_FORMATO, $L::VENCIDO] as $k)
            <div class="{{ $directorio['conteos'][$k] > 0 ? 'text-amber-800' : '' }}"><dt class="inline">{{ $L::NOMBRES[$k] }}:</dt> <dd class="inline">{{ $directorio['conteos'][$k] }}</dd></div>
        @endforeach
        <div><dt class="inline">Total:</dt> <dd class="inline">{{ $directorio['total'] }}</dd></div>
    </dl>

    <h3 class="mt-4 font-semibold text-gray-800">Juzgados por atender</h3>
    @if ($directorio['por_atender']->isEmpty())
        <p class="mt-2 text-gray-500">Todos los juzgados están al día.</p>
    @else
        <table class="mt-2 min-w-full text-left">
            <thead>
                <tr class="border-b">
                    <th class="p-2">Juzgado</th>
                    <th class="p-2">Estado</th>
                    <th class="p-2">Último estado</th>
                    <th class="p-2">Último intento</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($directorio['por_atender'] as $j)
                    <tr class="border-b">
                        <td class="p-2">{{ $j['nombre'] }}</td>
                        <td class="p-2">{{ $L::NOMBRES[$j['estado']] }}</td>
                        <td class="p-2">{{ $F::fecha($j['ultimo_estado']) }}</td>
                        <td class="p-2">{{ $F::fechaHora($j['ultimo_intento'], $zona) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="mt-4">{{ $directorio['por_atender']->links() }}</div>
    @endif
</section>
