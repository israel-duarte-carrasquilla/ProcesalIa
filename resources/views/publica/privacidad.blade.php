<x-publica-layout titulo="Política de tratamiento de datos personales — ProcesalIA">
    <div class="bg-yellow-100 border-y border-yellow-500 text-yellow-900">
        <p class="mx-auto max-w-3xl px-4 sm:px-6 py-3 font-semibold" role="note">Borrador en revisión — versión {{ config('procesalia.terminos_version') }}</p>
    </div>
    <article class="mx-auto max-w-3xl px-4 sm:px-6 py-10 text-gray-800 leading-relaxed [&_h2]:text-xl [&_h2]:font-bold [&_h2]:mt-8 [&_h2]:mb-2 [&_h2]:text-gray-900 [&_p]:mt-3 [&_ul]:mt-3 [&_ul]:list-disc [&_ul]:ps-6 [&_li]:mt-1">
        <h1 class="text-3xl font-bold text-gray-900">Política de tratamiento de datos personales</h1>
        <p class="text-sm text-gray-600">Versión {{ config('procesalia.terminos_version') }}</p>
        @php $e = config('procesalia.empresa'); @endphp
        <p>Esta política se expide en cumplimiento de la Ley 1581 de 2012, el Decreto 1377 de 2013 (compilado en el Decreto 1074 de 2015) y demás normas concordantes sobre protección de datos personales en Colombia.</p>
        <h2>1. Responsable del tratamiento</h2>
        <p>Responsable: <strong>{{ $e['razon_social'] }}</strong>, NIT {{ $e['nit'] }}, con domicilio en {{ $e['direccion'] }}, {{ $e['ciudad'] }}, teléfono {{ $e['telefono'] }}, correo <a class="underline" href="mailto:{{ $e['correo'] }}">{{ $e['correo'] }}</a> (en adelante, "ProcesalIA").</p>
        <h2>2. Datos que tratamos</h2>
        <ul>
            <li><strong>Usuarios de la plataforma:</strong> nombre, correo electrónico, rol, credenciales (la contraseña se almacena cifrada) y registros de actividad.</li>
            <li><strong>Contactos comerciales:</strong> nombre, empresa, correo, teléfono y mensaje que se envían por el formulario de contacto, junto con la dirección IP del visitante, que se guarda por seguridad y prevención de abuso y se incluye en el correo de notificación interna.</li>
            <li><strong>Datos de procesos judiciales:</strong> información de partes, radicados, actuaciones y publicaciones que provienen de fuentes públicas de la Rama Judicial.</li>
            <li><strong>Datos cargados por las organizaciones:</strong> casos y datos de sus propios clientes.</li>
        </ul>
        <p>Respecto de los datos de los clientes de cada organización, la organización es la responsable del tratamiento y de contar con la autorización de los titulares; ProcesalIA actúa como encargado y los trata únicamente por cuenta y según las instrucciones de la organización.</p>
        <h2>3. Finalidades</h2>
        <ul>
            <li>Prestar el servicio de vigilancia de procesos y guardar las actuaciones; los avisos por correo, webhook y API son funcionalidades que se habilitan en el plan contratado.</li>
            <li>Gestionar el registro, la aprobación, la autenticación y la administración de cuentas y roles.</li>
            <li>Atender solicitudes de información y elaborar propuestas comerciales.</li>
            <li>Facturar y cobrar el servicio, y cumplir obligaciones legales.</li>
            <li>Garantizar la seguridad de la plataforma y prevenir abusos (por ejemplo, mediante la dirección IP de las solicitudes de contacto).</li>
        </ul>
        <h2>4. Derechos del titular</h2>
        <p>El titular puede conocer, actualizar y rectificar sus datos; solicitar prueba de la autorización; ser informado del uso que se les ha dado; presentar quejas ante la Superintendencia de Industria y Comercio; revocar la autorización y solicitar la supresión de los datos cuando no se respeten los principios y garantías legales; y acceder gratuitamente a sus datos.</p>
        <h2>5. Consultas y reclamos</h2>
        <p>Las consultas y reclamos se presentan al correo <a class="underline" href="mailto:{{ $e['correo'] }}">{{ $e['correo'] }}</a> o a la dirección indicada arriba, identificando al titular y describiendo lo solicitado.</p>
        <ul>
            <li><strong>Consultas:</strong> se responden en un máximo de diez (10) días hábiles contados desde su recibo; si no es posible, se informará el motivo y la nueva fecha, que no superará cinco (5) días hábiles adicionales.</li>
            <li><strong>Reclamos</strong> (rectificación, actualización, supresión o revocatoria): se responden en un máximo de quince (15) días hábiles contados desde su recibo; si no es posible, se informará el motivo y la nueva fecha, que no superará ocho (8) días hábiles adicionales.</li>
        </ul>
        <h2>6. Transferencias y transmisiones</h2>
        <p>Para operar el servicio, ProcesalIA transmite datos a proveedores de alojamiento (hosting) y de envío de correo que actúan como encargados. Los datos pueden ser alojados o procesados por proveedores tecnológicos (alojamiento y correo) que podrían estar ubicados fuera de Colombia, mediante contratos de transmisión y medidas de seguridad, conforme a los artículos 26 y siguientes de la Ley 1581 de 2012 y al Decreto 1074 de 2015. No vendemos datos personales.</p>
        <h2>7. Seguridad</h2>
        <p>Aplicamos medidas técnicas y administrativas razonables, entre ellas aislamiento de los datos por organización, control de acceso por roles, almacenamiento cifrado de contraseñas y comunicaciones cifradas. Ningún sistema es completamente infalible.</p>
        <h2>8. Vigencia y conservación</h2>
        <p>Conservamos los datos según su tipo:</p>
        <ul>
            <li><strong>Usuarios:</strong> mientras exista la cuenta y, después, el tiempo necesario para cumplir obligaciones legales.</li>
            <li><strong>Solicitudes de contacto:</strong> 24 meses desde su creación.</li>
            <li><strong>Dirección IP de las solicitudes de contacto:</strong> 6 meses; luego se borra.</li>
            <li><strong>Registros de auditoría:</strong> el tiempo necesario para la seguridad y para cumplir obligaciones legales.</li>
            <li><strong>Datos de los clientes de las organizaciones:</strong> durante la vigencia del contrato; la organización es la responsable de esos datos.</li>
        </ul>
        <p>Esta política rige desde su publicación y cualquier cambio se informará con una nueva versión.</p>
        <h2>9. Cookies</h2>
        <p>Usamos únicamente una cookie de sesión, estrictamente necesaria para la seguridad y para mantener el inicio de sesión. No usamos cookies de publicidad.</p>
    </article>
</x-publica-layout>
