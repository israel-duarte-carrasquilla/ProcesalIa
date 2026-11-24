<x-guest-layout>
    @php($estado = $organizacion?->estado?->value)
    <h1 class="text-lg font-semibold text-gray-800">{{ $organizacion?->nombre }}</h1>

    <p class="mt-4 text-sm text-gray-700">
        @if ($estado === 'pendiente_aprobacion')
            Tu organización está pendiente de aprobación. Un administrador de la plataforma revisará tu solicitud. Vuelve a ingresar más tarde.
        @elseif ($estado === 'suspendida')
            Tu organización está suspendida. Comunícate con el equipo de ProcesalIA para reactivarla.
        @elseif ($estado === 'rechazada')
            La solicitud de tu organización fue rechazada. Comunícate con el equipo de ProcesalIA si crees que es un error.
        @elseif ($estado === 'activa')
            Tu organización está activa.
            <a class="underline" href="{{ route('dashboard') }}">Ir al panel</a>
        @else
            Tu cuenta no está asociada a una organización.
        @endif
    </p>

    <form method="POST" action="{{ route('logout') }}" class="mt-6">
        @csrf
        <x-primary-button>Cerrar sesión</x-primary-button>
    </form>
</x-guest-layout>
