<!DOCTYPE html>
<html lang="es-CO">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $titulo ?? 'ProcesalIA' }}</title>
        <meta name="description" content="{{ $descripcion ?? 'Vigilancia diaria de procesos judiciales en la Rama Judicial para firmas de abogados en Colombia.' }}">
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased bg-white">
        <a href="#contenido" class="sr-only focus:not-sr-only focus:absolute focus:left-2 focus:top-2 focus:z-50 focus:bg-white focus:px-3 focus:py-2 focus:rounded focus:ring-2 focus:ring-indigo-600">Saltar al contenido</a>

        <header class="border-b border-gray-200 bg-white">
            <div class="mx-auto max-w-6xl px-4 sm:px-6 py-4 flex items-center justify-between gap-3">
                <a href="{{ route('inicio') }}" class="text-xl font-bold text-indigo-800 rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-600">ProcesalIA</a>
                <nav class="flex items-center gap-3 sm:gap-5 text-sm" aria-label="Principal">
                    <a href="{{ route('login') }}" class="font-medium text-gray-700 hover:text-gray-900 rounded px-1 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-600">Ingresar</a>
                    <a href="{{ route('register') }}" class="rounded-md bg-indigo-700 px-3 py-2 font-semibold text-white hover:bg-indigo-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-indigo-600">Registrar mi empresa</a>
                </nav>
            </div>
        </header>

        <main id="contenido">
            {{ $slot }}
        </main>

        <footer class="border-t border-gray-200 bg-gray-50 mt-16">
            <div class="mx-auto max-w-6xl px-4 sm:px-6 py-8 text-sm text-gray-700 flex flex-col sm:flex-row gap-3 sm:items-center sm:justify-between">
                <p>Contacto: <a class="underline" href="mailto:{{ config('procesalia.empresa.correo') }}">{{ config('procesalia.empresa.correo') }}</a></p>
                <p class="flex flex-wrap gap-x-4 gap-y-1">
                    <a class="underline" href="{{ route('terminos') }}">Términos y condiciones</a>
                    <a class="underline" href="{{ route('privacidad') }}">Política de tratamiento de datos</a>
                </p>
            </div>
        </footer>
    </body>
</html>
