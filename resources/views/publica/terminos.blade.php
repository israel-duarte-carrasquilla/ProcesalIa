<x-publica-layout titulo="Términos y condiciones de uso — ProcesalIA">
    <div class="bg-yellow-100 border-y border-yellow-500 text-yellow-900">
        <p class="mx-auto max-w-3xl px-4 sm:px-6 py-3 font-semibold" role="note">Borrador en revisión — versión {{ config('procesalia.terminos_version') }}</p>
    </div>
    <article class="mx-auto max-w-3xl px-4 sm:px-6 py-10 text-gray-800 leading-relaxed [&_h2]:text-xl [&_h2]:font-bold [&_h2]:mt-8 [&_h2]:mb-2 [&_h2]:text-gray-900 [&_p]:mt-3 [&_ul]:mt-3 [&_ul]:list-disc [&_ul]:ps-6 [&_li]:mt-1">
        <h1 class="text-3xl font-bold text-gray-900">Términos y condiciones de uso</h1>
        <p class="text-sm text-gray-600">Versión {{ config('procesalia.terminos_version') }}</p>
        @php $e = config('procesalia.empresa'); @endphp
        <h2>1. Objeto del servicio</h2>
        <p>ProcesalIA es una plataforma web que vigila información pública de la Rama Judicial (Consulta de Procesos y Publicaciones Procesales) sobre los procesos que cada organización registra, guarda las actuaciones y publicaciones de forma estructurada. Los avisos por correo, webhook y API son funcionalidades que se habilitan en el plan contratado.</p>
        <p>El servicio es una herramienta de apoyo. No reemplaza la revisión directa del expediente ni de los estados oficiales, y no constituye asesoría jurídica. Las fuentes oficiales pueden presentar fallas, demoras o cambios de formato, y ProcesalIA no garantiza que la información esté siempre completa, actualizada o disponible.</p>
        <h2>2. Registro y aprobación de cuentas</h2>
        <p>Una empresa u organización se registra con los datos de su administrador. Toda cuenta nueva queda pendiente de aprobación por parte de ProcesalIA, que puede aprobarla, rechazarla o suspenderla a su criterio razonable. Hasta su aprobación no se podrán usar las funciones del servicio.</p>
        <h2>3. Cuentas y roles</h2>
        <p>El administrador de la organización invita a los demás usuarios y define su rol. Cada persona es responsable de custodiar sus credenciales y de toda actividad realizada con su cuenta. La organización responde por los usuarios que habilite.</p>
        <h2>4. Obligaciones del usuario</h2>
        <ul>
            <li>Suministrar información veraz y mantenerla actualizada.</li>
            <li>Usar el servicio conforme a la ley y solo para los procesos sobre los que tenga un interés o mandato legítimo.</li>
            <li>Contar con las autorizaciones necesarias para los datos personales que cargue en la plataforma.</li>
            <li>No intentar acceder a información de otras organizaciones, interferir con el servicio ni usarlo de forma abusiva o automatizada fuera de la API habilitada.</li>
        </ul>
        <h2>5. Disponibilidad y limitación de responsabilidad</h2>
        <p>ProcesalIA procura mantener el servicio disponible, pero no garantiza operación ininterrumpida ni libre de errores. En la máxima medida permitida por la ley, ProcesalIA no responde por perjuicios derivados de la omisión, demora o inexactitud de la información de las fuentes oficiales, de la indisponibilidad del servicio o de decisiones tomadas con base en él. El usuario debe verificar los términos y plazos procesales en las fuentes oficiales.</p>
        <h2>6. Tarifas</h2>
        <p>El servicio se cobra por caso, según el plan acordado con cada organización. Las condiciones económicas se informan en la propuesta o cotización y pueden ajustarse previo aviso.</p>
        <h2>7. Propiedad intelectual</h2>
        <p>La plataforma, su software, diseño y marcas son de ProcesalIA o de sus licenciantes. Se otorga a la organización una licencia limitada, no exclusiva e intransferible para usarla mientras su cuenta esté activa. Los datos que cada organización carga siguen siendo suyos.</p>
        <h2>8. Suspensión y terminación</h2>
        <p>ProcesalIA puede suspender o terminar una cuenta por incumplimiento de estos términos, falta de pago o uso indebido. La organización puede solicitar la terminación en cualquier momento. Al terminar, los datos se tratan conforme a la política de tratamiento de datos.</p>
        <h2>9. Modificaciones</h2>
        <p>Estos términos pueden modificarse. Cada versión tiene un identificador de fecha y se registra la versión aceptada por cada organización. Los cambios relevantes se informarán por los medios habituales.</p>
        <h2>10. Ley aplicable y contacto</h2>
        <p>Estos términos se rigen por las leyes de la República de Colombia, y las controversias se someterán a los jueces competentes en {{ $e['ciudad'] }}.</p>
        <p>Operador: <strong>{{ $e['razon_social'] }}</strong>, NIT {{ $e['nit'] }}, {{ $e['direccion'] }}, {{ $e['ciudad'] }}. Contacto: <a class="underline" href="mailto:{{ $e['correo'] }}">{{ $e['correo'] }}</a>.</p>
        <p>Consulta también la <a class="underline" href="{{ route('privacidad') }}">política de tratamiento de datos personales</a>.</p>
    </article>
</x-publica-layout>
