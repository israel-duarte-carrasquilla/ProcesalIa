@php
    $proximamente = ['Avisos por correo', 'API y webhooks para tus sistemas'];
    $caracteristicas = [
        ['Todos los autos del día', 'Cada actuación y publicación queda guardada de forma estructurada, con su fecha de fijación y el enlace al documento.'],
        ['Varios usuarios y roles', 'Invita a tu equipo y asigna a cada persona el rol que le corresponde.'],
        ['Avisos por correo', 'Recibe un aviso por correo cuando aparece una nueva actuación en tus casos.'],
        ['API y webhooks para tus sistemas', 'Conecta la información de tus casos con las herramientas que ya usas.'],
        ['Datos aislados por empresa', 'La información de cada empresa está separada de la de las demás.'],
    ];
    $campo = 'mt-1 block w-full rounded-md border-gray-400 shadow-sm focus:border-indigo-600 focus:ring-indigo-600 text-sm';
@endphp
<x-publica-layout titulo="ProcesalIA — Vigilancia de procesos judiciales">
    <section class="bg-indigo-50">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 py-16 sm:py-24 text-center">
            <h1 class="text-3xl sm:text-5xl font-bold tracking-tight text-gray-900">Vigilancia de procesos judiciales sin perder un solo auto</h1>
            <p class="mt-6 text-lg text-gray-700">Revisaremos a diario la Rama Judicial (Consulta de Procesos y Publicaciones Procesales) y te avisaremos de cada actuación, con su fecha de fijación y el enlace al documento.</p>
            <div class="mt-8 flex flex-col sm:flex-row gap-3 justify-center">
                <a href="{{ route('register') }}" class="rounded-md bg-indigo-700 px-5 py-3 font-semibold text-white hover:bg-indigo-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-indigo-600">Registrar mi empresa</a>
                <a href="{{ route('login') }}" class="rounded-md border border-indigo-700 bg-white px-5 py-3 font-semibold text-indigo-800 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-indigo-600">Ya tengo cuenta</a>
            </div>
            <p class="mt-4 text-sm text-gray-700">Estamos en lanzamiento: activamos las empresas por orden de registro.</p>
        </div>
    </section>

    <section class="mx-auto max-w-6xl px-4 sm:px-6 py-16" aria-labelledby="caracteristicas">
        <h2 id="caracteristicas" class="text-2xl font-bold text-center">Lo que obtienes</h2>
        <div class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($caracteristicas as [$titulo, $texto])
                <article class="rounded-lg border border-gray-200 p-6 shadow-sm">
                    <h3 class="font-semibold text-lg text-gray-900">{{ $titulo }}
                        @if (in_array($titulo, $proximamente, true))
                            <span class="ms-2 align-middle rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900">Próximamente</span>
                        @endif
                    </h3>
                    <p class="mt-2 text-gray-700">{{ $texto }}</p>
                </article>
            @endforeach
        </div>
    </section>

    <section class="bg-gray-50" aria-labelledby="como">
        <div class="mx-auto max-w-4xl px-4 sm:px-6 py-16">
            <h2 id="como" class="text-2xl font-bold text-center">¿Cómo empiezo?</h2>
            <ol class="mt-8 grid gap-6 sm:grid-cols-3">
                @foreach (['Registra tu empresa', 'La aprobamos', 'Invitas a tu equipo'] as $i => $paso)
                    <li class="rounded-lg bg-white border border-gray-200 p-6 text-center">
                        <span class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-indigo-700 text-white font-bold" aria-hidden="true">{{ $i + 1 }}</span>
                        <p class="mt-3 font-semibold">{{ $i + 1 }}. {{ $paso }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    <section id="contacto" class="mx-auto max-w-2xl px-4 sm:px-6 py-16 scroll-mt-4" aria-labelledby="planes">
        <h2 id="planes" class="text-2xl font-bold text-center">Planes según el número de casos</h2>
        <p class="mt-3 text-center text-gray-700">Cuéntanos cuántos casos manejas y te enviamos una propuesta.</p>

        @if (session('contacto_ok'))
            <div role="status" class="mt-6 rounded-md border border-green-700 bg-green-50 p-4 text-green-900">{{ session('contacto_ok') }}</div>
        @endif

        <form method="POST" action="{{ route('contacto.store') }}" class="mt-8 space-y-4" novalidate>
            @csrf
            <h3 class="text-lg font-semibold">Solicitar información</h3>

            <div>
                <x-input-label for="c_nombre" value="Nombre *" />
                <input id="c_nombre" name="nombre" type="text" required autocomplete="name" value="{{ old('nombre') }}" class="{{ $campo }}">
                <x-input-error :messages="$errors->get('nombre')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="c_empresa" value="Empresa *" />
                <input id="c_empresa" name="empresa" type="text" required autocomplete="organization" value="{{ old('empresa') }}" class="{{ $campo }}">
                <x-input-error :messages="$errors->get('empresa')" class="mt-1" />
            </div>
            <div>
                <x-input-label for="c_correo" value="Correo electrónico *" />
                <input id="c_correo" name="correo" type="email" required autocomplete="email" value="{{ old('correo') }}" class="{{ $campo }}">
                <x-input-error :messages="$errors->get('correo')" class="mt-1" />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <x-input-label for="c_telefono" value="Teléfono (opcional)" />
                    <input id="c_telefono" name="telefono" type="tel" maxlength="30" autocomplete="tel" value="{{ old('telefono') }}" class="{{ $campo }}">
                    <x-input-error :messages="$errors->get('telefono')" class="mt-1" />
                </div>
                <div>
                    <x-input-label for="c_casos" value="Casos aproximados (opcional)" />
                    <input id="c_casos" name="casos_aproximados" type="number" min="0" max="100000" value="{{ old('casos_aproximados') }}" class="{{ $campo }}">
                    <x-input-error :messages="$errors->get('casos_aproximados')" class="mt-1" />
                </div>
            </div>
            <div>
                <x-input-label for="c_mensaje" value="Mensaje (opcional)" />
                <textarea id="c_mensaje" name="mensaje" rows="4" maxlength="2000" class="{{ $campo }}">{{ old('mensaje') }}</textarea>
                <x-input-error :messages="$errors->get('mensaje')" class="mt-1" />
            </div>

            {{-- Honeypot: oculto para personas; los bots lo llenan. --}}
            <div class="absolute -left-[9999px]" aria-hidden="true">
                <label for="c_sitio_web">No llenar este campo</label>
                <input id="c_sitio_web" name="sitio_web" type="text" tabindex="-1" autocomplete="off" value="">
            </div>

            <div>
                <label class="flex items-start gap-2 text-sm text-gray-800">
                    <input type="checkbox" name="acepta_tratamiento" value="1" required @checked(old('acepta_tratamiento')) class="mt-1 rounded border-gray-400 text-indigo-700 focus:ring-indigo-600">
                    <span>Acepto la <a href="{{ route('privacidad') }}" target="_blank" rel="noopener" class="underline text-indigo-800">política de tratamiento de datos personales</a>.</span>
                </label>
                <x-input-error :messages="$errors->get('acepta_tratamiento')" class="mt-1" />
            </div>

            <button type="submit" class="w-full sm:w-auto rounded-md bg-indigo-700 px-5 py-3 font-semibold text-white hover:bg-indigo-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-indigo-600">Solicitar información</button>
        </form>
    </section>
</x-publica-layout>
