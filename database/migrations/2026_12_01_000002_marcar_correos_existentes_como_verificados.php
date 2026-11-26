<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El usuario pasa a exigir correo verificado (MustVerifyEmail). Los usuarios que ya
 * usaban la plataforma no se bloquean: se marcan como verificados. No se marcan las
 * invitaciones pendientes (su correo se verifica al aceptarlas) ni quienes se registraron
 * y su organización sigue pendiente (verán la pantalla de verificación).
 */
return new class extends Migration
{
    public function up(): void
    {
        // El registro público siempre fijó invitacion_aceptada_at, que no prueba el correo: quien se
        // registró y sigue pendiente debe confirmarlo (así activa su organización si corresponde).
        DB::table('users')
            ->whereNull('email_verified_at')
            ->whereNotNull('invitacion_aceptada_at')
            ->whereNotIn('organizacion_id', DB::table('organizaciones')
                ->select('id')
                ->where('origen', 'registro')
                ->where('estado', 'pendiente_aprobacion'))
            ->update(['email_verified_at' => now()]);
        // whereNotIn excluye las filas con organizacion_id NULL (superadmins): se marcan aparte.
        DB::table('users')
            ->whereNull('email_verified_at')
            ->whereNotNull('invitacion_aceptada_at')
            ->whereNull('organizacion_id')
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        // Sin reversa: no se sabe qué usuarios estaban verificados antes.
    }
};
