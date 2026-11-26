{{-- Corridas de estados (Plan 2c): la última y las de hoy. Solo conteos (ResumenCorrida): nunca radicados ni juzgados. --}}
@php($F = \App\Presentacion\FichaCaso::class)
@php($hora = fn (?string $iso) => $iso === null ? '—' : \Illuminate\Support\Carbon::parse($iso)->setTimezone($zona)->format('H:i'))
<section class="bg-white shadow-sm sm:rounded-lg p-6 text-sm overflow-x-auto">
    <h3 class="font-semibold text-gray-800">Última corrida de estados</h3>
    @php($u = $corridas['ultima'])
    @if ($u === null)
        <p class="mt-2 text-gray-500">Sin corridas de estados registradas</p>
    @else
        <p class="mt-2">{{ $F::fechaHora($u->inicio === null ? null : \Illuminate\Support\Carbon::parse($u->inicio), $zona) }} (estados del {{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $u->dia)->format('d/m/Y') }}; los conteos de los juzgados se suman al terminar sus trabajos)</p>
        <dl class="mt-2 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-0.5">
            <div><dt class="inline">Juzgados consultados:</dt> <dd class="inline">{{ $u->juzgados }}</dd></div>
            <div><dt class="inline">Estados encontrados:</dt> <dd class="inline">{{ $u->estadosEncontrados }}; leídos: {{ $u->estadosLeidos }}; <span class="{{ $u->estadosIncompletos > 0 ? 'text-amber-800' : '' }}">incompletos: {{ $u->estadosIncompletos }}</span></dd></div>
            <div><dt class="inline">Filas de radicados seguidos:</dt> <dd class="inline">{{ $u->filasSeguidas }}</dd></div>
            <div><dt class="inline">Casos a la cola prioritaria:</dt> <dd class="inline">{{ $u->casosPrioritaria }}</dd></div>
            <div class="{{ $u->sinFormato > 0 ? 'text-amber-800' : '' }}"><dt class="inline">Juzgados sin formato:</dt> <dd class="inline">{{ $u->sinFormato }}</dd></div>
            <div class="{{ $u->sinPrefijo > 0 ? 'text-amber-800' : '' }}"><dt class="inline">Juzgados sin prefijo:</dt> <dd class="inline">{{ $u->sinPrefijo }}</dd></div>
            <div class="{{ $u->prefijoSinResultados > 0 ? 'text-amber-800' : '' }}"><dt class="inline">Juzgados con prefijo vencido:</dt> <dd class="inline">{{ $u->prefijoSinResultados }}</dd></div>
            <div><dt class="inline">Casos por radicado:</dt> <dd class="inline">{{ $u->porRadicado }}</dd></div>
            <div class="{{ $u->fallidos > 0 ? 'text-red-700' : '' }}"><dt class="inline">Juzgados con falla:</dt> <dd class="inline">{{ $u->fallidos }}</dd></div>
        </dl>
    @endif

    <h3 class="mt-4 font-semibold text-gray-800">Corridas de hoy</h3>
    @if ($corridas['hoy'] === [])
        <p class="mt-2 text-gray-500">Ninguna corrida hoy.</p>
    @else
        <table class="mt-2 min-w-full text-left">
            <thead>
                <tr class="border-b">
                    <th class="p-2">Hora</th>
                    <th class="p-2 text-right">Juzgados</th>
                    <th class="p-2 text-right">Encontrados</th>
                    <th class="p-2 text-right">Leídos</th>
                    <th class="p-2 text-right">Incompletos</th>
                    <th class="p-2 text-right">Filas</th>
                    <th class="p-2 text-right">Prioritaria</th>
                    <th class="p-2 text-right">Sin formato</th>
                    <th class="p-2 text-right">Sin prefijo</th>
                    <th class="p-2 text-right">Prefijo vencido</th>
                    <th class="p-2 text-right">Por radicado</th>
                    <th class="p-2 text-right">Fallas</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($corridas['hoy'] as $c)
                    <tr class="border-b">
                        <td class="p-2">{{ $hora($c->inicio) }}</td>
                        <td class="p-2 text-right">{{ $c->juzgados }}</td>
                        <td class="p-2 text-right">{{ $c->estadosEncontrados }}</td>
                        <td class="p-2 text-right">{{ $c->estadosLeidos }}</td>
                        <td class="p-2 text-right">{{ $c->estadosIncompletos }}</td>
                        <td class="p-2 text-right">{{ $c->filasSeguidas }}</td>
                        <td class="p-2 text-right">{{ $c->casosPrioritaria }}</td>
                        <td class="p-2 text-right">{{ $c->sinFormato }}</td>
                        <td class="p-2 text-right">{{ $c->sinPrefijo }}</td>
                        <td class="p-2 text-right">{{ $c->prefijoSinResultados }}</td>
                        <td class="p-2 text-right">{{ $c->porRadicado }}</td>
                        <td class="p-2 text-right {{ $c->fallidos > 0 ? 'text-red-700' : '' }}">{{ $c->fallidos }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</section>
