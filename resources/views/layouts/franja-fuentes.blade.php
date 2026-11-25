{{-- Franja de caída de una fuente de la Rama Judicial (incidente abierto). Datos de IncidenteFuente::abiertosParaFranja(). --}}
@if (! empty($incidentes))
    @php
        $zona = config('app.display_timezone', 'America/Bogota');
        $hoy = now($zona)->toDateString();
    @endphp
    <div class="bg-amber-100 border-b border-amber-300 text-amber-900" role="status">
        <div class="max-w-7xl mx-auto py-2 px-4 sm:px-6 lg:px-8 text-sm">
            @foreach ($incidentes as $incidente)
                @php
                    $inicio = \Illuminate\Support\Carbon::parse($incidente['inicio_at'])->setTimezone($zona);
                    $desde = $inicio->toDateString() === $hoy
                        ? 'las '.$inicio->format('H:i')
                        : 'el '.$inicio->format('d/m/Y').' a las '.$inicio->format('H:i');
                @endphp
                <p>
                    <strong>{{ \App\Recoleccion\MonitorDisponibilidad::sujeto($incidente['fuente']) }} {{ \App\Recoleccion\MonitorDisponibilidad::verbo($incidente['fuente'], 'no responde', 'no responden') }} desde {{ $desde }}.</strong>
                    Es un servicio de la Rama Judicial, no de ProcesalIA. Seguimos verificando y nos pondremos al día automáticamente.
                </p>
            @endforeach
        </div>
    </div>
@endif
