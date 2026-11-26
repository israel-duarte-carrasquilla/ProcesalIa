<x-guest-layout>
    @php($estado = $organizacion?->estado?->value)
    <h1 class="text-lg font-semibold text-gray-800">{{ $organizacion?->nombre }}</h1>

    @if (session('status') === 'verification-link-sent')
        <p class="mt-4 text-sm font-medium text-green-700">Te enviamos un nuevo enlace de verificación a tu correo.</p>
    @elseif (session('status'))
        <p class="mt-4 text-sm font-medium text-green-700">{{ session('status') }}</p>
    @endif
    @if (session('error'))
        <p class="mt-4 text-sm font-medium text-red-700">{{ session('error') }}</p>
    @endif

    <p class="mt-4 text-sm text-gray-700">
        @if ($estado === 'pendiente_aprobacion')
            Tu organización está pendiente de aprobación. Para empezar a usarla:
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

    @if ($estado === 'pendiente_aprobacion')
        <ol class="mt-4 space-y-4 text-sm text-gray-700 list-decimal ps-5">
            <li>
                <span class="font-semibold">Confirma tu correo.</span>
                @if ($correoVerificado)
                    <span class="text-green-700">Listo, tu correo está confirmado.</span>
                @else
                    Abre el enlace que te enviamos a tu correo.
                    <form method="POST" action="{{ route('verification.send') }}" class="mt-2">
                        @csrf
                        <button type="submit" class="underline text-indigo-700">Reenviar el enlace</button>
                    </form>
                @endif
            </li>
            <li>
                @if ($facturacionCompleta)
                    <span class="font-semibold">Datos de facturación completos.</span>
                    @if ($correoVerificado)
                        Un integrante de ProcesalIA revisará tu solicitud.
                    @else
                        Apenas confirmes tu correo, podrás usar ProcesalIA.
                    @endif
                @else
                    <span class="font-semibold">Completa los datos de facturación</span> para usar ProcesalIA apenas confirmes tu correo.
                    Si prefieres no hacerlo ahora, un integrante de ProcesalIA revisará y aprobará tu solicitud.
                @endif
            </li>
        </ol>

        @if (! $facturacionCompleta && $puedeCompletarFacturacion)
            @php($campo = fn (string $n) => old($n, $organizacion->getAttribute($n) instanceof \BackedEnum ? $organizacion->getAttribute($n)->value : $organizacion->getAttribute($n)))
            <form method="POST" action="{{ route('cuenta.facturacion') }}" class="mt-6 border-t border-gray-200 pt-4">
                @csrf
                <h2 class="text-sm font-semibold text-gray-800">Datos de facturación</h2>

                <div class="mt-3">
                    <x-input-label for="facturacion_nombre" value="Nombres y apellidos o razón social" />
                    <x-text-input id="facturacion_nombre" class="block mt-1 w-full" type="text" name="facturacion_nombre" :value="$campo('facturacion_nombre')" required maxlength="255" />
                    <x-input-error :messages="$errors->get('facturacion_nombre')" class="mt-2" />
                </div>

                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div>
                        <x-input-label for="tipo_identificacion" value="Tipo de identificación" />
                        <select id="tipo_identificacion" name="tipo_identificacion" class="block mt-1 w-full border-gray-300 rounded-md shadow-sm" required>
                            <option value="">Seleccione…</option>
                            @foreach ($tipos as $tipo)
                                <option value="{{ $tipo->value }}" @selected($campo('tipo_identificacion') === $tipo->value)>{{ $tipo->etiqueta() }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('tipo_identificacion')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="numero_identificacion" value="Número de identificación" />
                        <x-text-input id="numero_identificacion" class="block mt-1 w-full" type="text" name="numero_identificacion" :value="$campo('numero_identificacion')" required maxlength="30" />
                        <p class="mt-1 text-xs text-gray-500">NIT con dígito de verificación, p. ej. 900.123.456-8.</p>
                        <x-input-error :messages="$errors->get('numero_identificacion')" class="mt-2" />
                    </div>
                </div>

                <div class="mt-4">
                    <x-input-label for="correo_facturacion" value="Correo de facturación (donde llega la factura electrónica)" />
                    <x-text-input id="correo_facturacion" class="block mt-1 w-full" type="email" name="correo_facturacion" :value="$campo('correo_facturacion')" required maxlength="255" />
                    <x-input-error :messages="$errors->get('correo_facturacion')" class="mt-2" />
                </div>

                <x-primary-button class="mt-4">Guardar datos de facturación</x-primary-button>
            </form>
        @endif
    @endif

    <form method="POST" action="{{ route('logout') }}" class="mt-6">
        @csrf
        <x-primary-button>Cerrar sesión</x-primary-button>
    </form>
</x-guest-layout>
