{{-- Capacidad de la confirmación continua (revisión ligera de CPNU, Task 11) en un día hábil: mismo cálculo que ConfirmacionContinua, ritmo adaptativo de CPNU y cobertura de 24 h. Solo conteos. --}}
<div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
    <h3 class="font-semibold text-gray-800">Capacidad de confirmación</h3>
    <dl class="mt-2 space-y-0.5">
        <div><dt class="inline">Casos activos:</dt> <dd class="inline">{{ $capacidad['casos'] }}</dd></div>
        <div><dt class="inline">Meta: todos los casos cada día (revisión ligera de CPNU).</dt></div>
        <div><dt class="inline">Necesarios por día:</dt> <dd class="inline">{{ $capacidad['necesarios_dia'] }}</dd></div>
        <div><dt class="inline">Capacidad estimada por día:</dt> <dd class="inline">{{ $capacidad['capacidad_dia'] }} ({{ $capacidad['segundos_por_caso'] }} s por caso)</dd></div>
        <div class="{{ $capacidad['deficit_dia'] > 0 ? 'font-semibold text-red-700' : '' }}"><dt class="inline">Déficit por día:</dt> <dd class="inline">{{ $capacidad['deficit_dia'] }}</dd></div>
        <div><dt class="inline">Pausa actual de CPNU (ritmo adaptativo):</dt> <dd class="inline">{{ $capacidad['pausa_ms'] }} ms; latencia media: {{ $capacidad['latencia_ms'] === null ? 'sin medir' : $capacidad['latencia_ms'].' ms' }}</dd></div>
        <div><dt class="inline">Capacidad estimada de la revisión ligera (86400 × 0,9 / (pausa + latencia)):</dt> <dd class="inline">{{ $capacidad['capacidad_ritmo_dia'] }} casos por día</dd></div>
        @php($cob = $capacidad['cobertura'])
        <div class="{{ $cob['deficit'] > 0 ? 'font-semibold text-amber-800' : '' }}"><dt class="inline">Casos revisados en las últimas 24 h:</dt> <dd class="inline">{{ $cob['revisados'] }} de {{ $cob['casos'] }} ({{ $cob['porcentaje'] }} %); Déficit: {{ $cob['deficit'] }}</dd></div>
    </dl>
</div>
