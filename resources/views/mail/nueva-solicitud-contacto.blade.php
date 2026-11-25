Nueva solicitud de información en ProcesalIA

Nombre: {{ $solicitud->nombre }}
Empresa: {{ $solicitud->empresa }}
Correo: {{ $solicitud->correo }}
Teléfono: {{ $solicitud->telefono ?: '—' }}
Casos aproximados: {{ $solicitud->casos_aproximados ?? '—' }}
IP: {{ $solicitud->ip ?: '—' }}

Mensaje:
{{ $solicitud->mensaje ?: '—' }}
