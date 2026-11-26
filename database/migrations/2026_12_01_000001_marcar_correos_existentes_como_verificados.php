<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El usuario pasa a exigir correo verificado (MustVerifyEmail). Los usuarios que ya
 * usaban la plataforma no se bloquean: se marcan como verificados. Las invitaciones
 * pendientes no: su correo se verifica al aceptar la invitación.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNull('email_verified_at')
            ->whereNotNull('invitacion_aceptada_at')
            ->update(['email_verified_at' => now()]);
    }

    public function down(): void
    {
        // Sin reversa: no se sabe qué usuarios estaban verificados antes.
    }
};
