{{-- Capacidad de la confirmación continua en un día hábil (mismo cálculo que ConfirmacionContinua). Solo conteos. --}}
<div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
    <h3 class="font-semibold text-gray-800">Capacidad de confirmación</h3>
    <dl class="mt-2 space-y-0.5">
        <div><dt class="inline">Casos activos:</dt> <dd class="inline">{{ $capacidad['casos'] }}</dd></div>
        <div><dt class="inline">Objetivo: confirmar cada caso cada (CONFIRMACION_CADA_DIAS) días hábiles:</dt> <dd class="inline">{{ $capacidad['cada_dias'] }}</dd></div>
        <div><dt class="inline">Necesarios por día:</dt> <dd class="inline">{{ $capacidad['necesarios_dia'] }}</dd></div>
        <div><dt class="inline">Capacidad estimada por día:</dt> <dd class="inline">{{ $capacidad['capacidad_dia'] }} ({{ $capacidad['segundos_por_caso'] }} s por caso)</dd></div>
        <div class="{{ $capacidad['deficit_dia'] > 0 ? 'font-semibold text-red-700' : '' }}"><dt class="inline">Déficit por día:</dt> <dd class="inline">{{ $capacidad['deficit_dia'] }}</dd></div>
    </dl>
</div>
