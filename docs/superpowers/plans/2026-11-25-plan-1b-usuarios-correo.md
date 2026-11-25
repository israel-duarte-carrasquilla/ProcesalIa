# ProcesalIA — Plan 1b: Gestión de usuarios y correo

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Que cada organización tenga usuarios reales: invitaciones por correo para definir la propia contraseña, gestión de usuarios por el administrador de la organización y por el superadministrador, y desactivación (nunca borrado) con reglas de seguridad.

**Architecture:** Acciones de dominio (`app/Acciones`) con las reglas (invitar, cambiar rol, desactivar, reactivar), reutilizadas por dos interfaces (organización y plataforma). Columna `users.desactivado_at`; bloqueo en el login y middleware que cierra sesiones de usuarios desactivados. Invitaciones con un *password broker* propio de 7 días. Correo por SMTP (Spacemail) ya configurado en el servidor.

**Tech Stack:** Laravel 12, PHP 8.2, Blade/Tailwind (Breeze), notificaciones de Laravel. Sin dependencias nuevas.

**Spec:** `docs/superpowers/specs/2026-11-24-procesalia-design.md` (sección 6.11.1, más 6.2 y 6.10)

## Global Constraints

- PHP 8.2.36 (sin sintaxis exclusiva de 8.3+). Sin dependencias nuevas.
- Roles exactos: `superadmin`, `finanzas_plataforma` (plataforma, `organizacion_id` null); `admin_organizacion`, `abogado`, `asistente`, `analista`, `finanzas` (organización).
- `rol` y `organizacion_id` nunca asignables en masa (asignar explícitamente).
- Nunca se borran usuarios: se desactivan (`desactivado_at`).
- Nadie elige la contraseña de otro: toda alta envía invitación para definirla.
- Todo cambio de usuario/rol se audita con `App\Support\Auditar::registrar(...)`: `usuario.invitado`, `usuario.rol_cambiado`, `usuario.desactivado`, `usuario.reactivado`.
- Recursos no visibles para el usuario actual → 404 (no 403 ni datos).
- Textos de interfaz y correos en español. Commits pequeños con prefijo; mensajes terminan con las dos líneas de atribución.

## Review Focus

1. **Desactivar al último administrador activo** de una organización, o al último superadministrador, o a sí mismo → error claro y nada cambia. Prueba en Task 1.
2. **Usuario desactivado con sesión abierta** → en la siguiente petición se cierra la sesión y va al login con mensaje; tampoco puede iniciar sesión ni restablecer contraseña para entrar. Prueba en Task 1.
3. **Administrador manipula el formulario** para asignar `superadmin`/`finanzas_plataforma`, o para actuar sobre un usuario de otra organización por ID en la URL → validación falla / 404. Pruebas en Task 3.
4. **Enlace de invitación vencido o ya usado** → mensaje claro y opción de pedir reenvío al administrador; invitar un correo que ya existe (en cualquier organización) → error de validación sin revelar a qué organización pertenece. Pruebas en Task 2.
5. **Fallo del servidor de correo al invitar** → el usuario queda creado, la interfaz avisa que el correo no salió y permite reenviar; no hay error 500. Prueba en Task 2.

---

### Task 1: Desactivación de usuarios

**Files:**
- Create: migración `add_desactivado_at_to_users_table`, `app/Acciones/DesactivarUsuario.php`, `app/Acciones/ReactivarUsuario.php`, `app/Http/Middleware/UsuarioActivo.php`
- Modify: `app/Models/User.php`, `app/Http/Requests/Auth/LoginRequest.php`, `bootstrap/app.php` (middleware en el grupo `web`), controlador de envío de enlace de restablecimiento (no enviar a desactivados)
- Test: `tests/Feature/Usuarios/DesactivacionTest.php`

**Interfaces:**
- Produces:
  - `users.desactivado_at` (timestamp nullable). `User::estaActivo(): bool`; scope `User::activos()`.
  - `DesactivarUsuario::ejecutar(User $objetivo, User $por): void` y `ReactivarUsuario::ejecutar(User $objetivo, User $por): void` — transaccionales, auditadas. Reglas: `$por` debe ser superadmin, o `admin_organizacion` de la misma organización que `$objetivo` (y `$objetivo` no de plataforma); no a sí mismo; no al último `admin_organizacion` activo de su organización; no al último `superadmin` activo. Violaciones → `\DomainException` con mensaje en español; falta de permiso → `AuthorizationException`.
  - Al desactivar: borra sus filas en `sessions` y rota `remember_token`.
  - Middleware `UsuarioActivo` (grupo `web`): si el usuario autenticado está desactivado → logout, invalidar sesión, redirigir a `login` con mensaje "Tu usuario está desactivado."

- [ ] **Step 1: Write the failing tests** (`DesactivacionTest`): admin desactiva a un abogado de su org → `desactivado_at` no nulo + auditoría `usuario.desactivado`; no puede desactivarse a sí mismo; no puede desactivar al último admin activo; superadmin no puede desactivar al último superadmin activo; admin de otra org → `AuthorizationException`; usuario desactivado no puede iniciar sesión (mensaje de credenciales genérico); usuario desactivado con sesión abierta → GET `/dashboard` redirige a `login` y ya no está autenticado; reactivar devuelve acceso y audita `usuario.reactivado`; solicitar enlace de restablecimiento para un desactivado no envía notificación (`Notification::fake()`).
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS; romper a propósito la regla del último admin y ver fallar la prueba; revertir.
- [ ] **Step 5: Commit** `feat: desactivación de usuarios con reglas de seguridad`.

### Task 2: Invitaciones por correo

**Files:**
- Create: migración `add_invitacion_aceptada_at_to_users_table`, `app/Acciones/InvitarUsuario.php`, `app/Acciones/ResultadoInvitacion.php`, `app/Notifications/InvitacionUsuario.php`, `app/Console/Commands/ProbarCorreo.php`
- Modify: `config/auth.php` (broker `invitaciones`: misma tabla de tokens, `expire` 10080 minutos), vistas de restablecer contraseña (texto "Define tu contraseña" cuando viene de invitación, opcional vía parámetro), `OrganizacionesController::store` / `CrearOrganizacionActiva` (usar `InvitarUsuario` en lugar de `Password::sendResetLink`)
- Test: `tests/Feature/Usuarios/InvitacionTest.php`

**Interfaces:**
- Consumes: `DesactivarUsuario` (no), `Rol`, `Auditar`.
- Produces:
  - `InvitarUsuario::ejecutar(?Organizacion $org, User $por, string $nombre, string $email, Rol $rol): ResultadoInvitacion` — crea el usuario (contraseña aleatoria inutilizable), asigna `rol`/`organizacion_id` explícitamente, audita `usuario.invitado`, envía `InvitacionUsuario` con token del broker `invitaciones`. Reglas: roles de plataforma solo con `$org === null` y `$por` superadmin; roles de organización requieren `$org` y `$por` superadmin o `admin_organizacion` de esa org; correo único global (normalizado a minúsculas). Si el envío falla: el usuario queda creado, se registra el error con `report()` y `ResultadoInvitacion::correoEnviado()` es false.
  - `InvitarUsuario::reenviar(User $objetivo, User $por): bool` (mismas reglas de permiso; solo si nunca definió contraseña, ver `invitacion_aceptada_at`).
  - Columna `users.invitacion_aceptada_at` (nullable) — se marca al definir la contraseña por el enlace.
  - `InvitacionUsuario` (mail): asunto "Te invitaron a ProcesalIA", nombre de la organización (o "ProcesalIA" para plataforma), botón "Definir mi contraseña", aviso de vencimiento en 7 días.
  - Comando `procesalia:probar-correo {email}`: envía un correo de prueba e imprime éxito o el error del transporte (sin credenciales).

- [ ] **Step 1: Write the failing tests:** invitar abogado → usuario con rol/org correctos, notificación enviada al correo, auditoría; admin invitando `superadmin` → `AuthorizationException`/validación; correo existente en otra org → error de validación con texto que no menciona la otra organización; enlace válido define contraseña, marca `invitacion_aceptada_at` y permite iniciar sesión; enlace usado dos veces → mensaje "El enlace ya no es válido"; token de más de 7 días → inválido; fallo de transporte (`Notification` que lanza excepción) → usuario creado, `correoEnviado() === false`, sin excepción; comando de prueba con `Mail::fake()` envía 1 correo.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** `feat: invitaciones por correo y comando de prueba de correo`.

### Task 3: Usuarios de la organización (administrador)

**Files:**
- Create: `app/Http/Controllers/UsuariosController.php`, `app/Policies/UserPolicy.php`, vistas `resources/views/usuarios/{index,create}.blade.php`
- Modify: `routes/web.php`, `resources/views/layouts/navigation.blade.php` (enlace "Usuarios" para `admin_organizacion`)
- Test: `tests/Feature/Usuarios/UsuariosOrganizacionTest.php`

**Interfaces:**
- Consumes: `InvitarUsuario`, `DesactivarUsuario`, `ReactivarUsuario` (Tasks 1–2).
- Produces: rutas con `['auth','organizacion.activa']`, solo `admin_organizacion` (403 a otros roles): `GET /usuarios`, `GET /usuarios/invitar`, `POST /usuarios`, `PATCH /usuarios/{usuario}/rol`, `POST /usuarios/{usuario}/desactivar`, `POST /usuarios/{usuario}/reactivar`, `POST /usuarios/{usuario}/reenviar`. `{usuario}` fuera de la organización → 404. Cambio de rol: solo roles de organización; no puede quitarse a sí mismo el rol de admin si es el último admin activo; audita `usuario.rol_cambiado` con antes/después.
- Listado: nombre, correo, rol, estado (activo / invitación pendiente / desactivado), acciones.

- [ ] **Step 1: Write the failing tests:** admin ve solo usuarios de su org; invita con rol `asistente` → aparece "invitación pendiente"; POST con `rol=superadmin` → error de validación; PATCH rol de usuario de otra org → 404; abogado en `/usuarios` → 403; degradarse a sí mismo siendo último admin → error; desactivar/reactivar desde la interfaz funciona y audita; enlace "Usuarios" visible solo para admin.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** `feat: gestión de usuarios de la organización`.

### Task 4: Usuarios desde la plataforma (superadministrador)

**Files:**
- Create: `app/Http/Controllers/Plataforma/UsuariosOrganizacionController.php`, `app/Http/Controllers/Plataforma/UsuariosPlataformaController.php`, vistas `resources/views/plataforma/usuarios/{organizacion,plataforma}.blade.php` (reutilizar parciales de Task 3)
- Modify: `routes/web.php`, `resources/views/plataforma/organizaciones/index.blade.php` (enlace "Usuarios" por organización y contador de usuarios activos), navegación (enlace "Usuarios de plataforma")
- Test: `tests/Feature/Usuarios/UsuariosPlataformaTest.php`

**Interfaces:**
- Produces: bajo `['auth','superadmin']`: `GET /plataforma/organizaciones/{organizacion}/usuarios`, `POST` (invitar con rol de organización), y desactivar/reactivar/reenviar para esos usuarios; `GET /plataforma/usuarios`, `POST` (invitar `superadmin` o `finanzas_plataforma`), desactivar/reactivar/reenviar de usuarios de plataforma. El superadmin ve nombre, correo, rol y estado de usuarios de una organización, **no** sus casos.

- [ ] **Step 1: Write the failing tests:** superadmin invita el primer `admin_organizacion` a una organización existente sin usuarios → creado e invitado; superadmin invita `finanzas_plataforma` en `/plataforma/usuarios`; intentar rol de plataforma en el formulario de organización → validación; admin_organizacion en `/plataforma/usuarios` → 403; superadmin no puede desactivarse a sí mismo; el índice de organizaciones muestra el contador de usuarios activos.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implementar.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5: Commit** `feat: gestión de usuarios desde la plataforma`.

### Task 5: Despliegue y verificación (con el dueño)

- [ ] **Step 1:** Unir a `main` (squash) tras la revisión final y desplegar con `desplegar.sh` (comandos del runbook, sección "Datos verificados").
- [ ] **Step 2:** Marcar `desactivado_at` del usuario `procesalia@solutiontech.lat` (ya sin rol) con `DesactivarUsuario` ejecutado por `israel@solutiontech.lat`, para que quede bloqueado también por la nueva regla.
- [ ] **Step 3:** `php artisan procesalia:probar-correo israel@solutiontech.lat` → el dueño confirma que llegó.
- [ ] **Step 4:** El dueño invita el primer administrador de cada organización desde `/plataforma/organizaciones/{id}/usuarios`.
- [ ] **Step 5:** Agregar `scripts/poner-clave-correo.php` (versión ya probada en el servidor) y actualizar `docs/runbook.md` (correo, cómo poner la clave) y `CLAUDE.md` si cambió alguna convención.
