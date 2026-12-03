# ProcesalIA

## Propósito

ProcesalIA es una plataforma web en la nube, multi-organización, que vigila los procesos judiciales de cada organización en las fuentes públicas de la Rama Judicial, guarda cada actuación y publicación de forma estructurada, avisa por correo y webhook, y expone una API para que cada organización conecte sus propios sistemas. Se cobra por caso. Reemplaza al "Monitor de Estados" anterior (Python/WhatsApp), que perdía autos, mezclaba estados de otros días y mezclaba instancias. Éxito = un abogado nunca se entera tarde de un auto, ninguna providencia del día se pierde y ningún estado de otro día aparece como nuevo.

## Stack

- Laravel 12, PHP 8.2 (producción: 8.2.36), Blade + Tailwind (Laravel Breeze), Vite.
- MariaDB 11.4 en producción (Spaceship); pruebas locales con SQLite en memoria; CI con MySQL 8.0 (compatible para lo que usamos; no hay CI con MariaDB).

## Cómo correr

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm ci && npm run build
php artisan serve
```

## Cómo probar

```bash
php artisan test
php artisan test --filter=NombreDeLaPrueba
```

Las pruebas usan SQLite en memoria (`phpunit.xml`). El CI corre la suite contra MySQL 8.0 para detectar diferencias entre motores.

Trampa (búsqueda del portal de Publicaciones Procesales): busque siempre con frase exacta entre comillas. `"<prefijo>_<DD-MM-AAAA>"` trae el estado de ese día (~2 s) y `"<prefijo>"` sin fecha trae la primera página del juzgado (~2-15 s). Nunca busque sin comillas (cientos de miles de resultados) ni termine la frase en `_` (más de 30 s). Muchos juzgados no titulan sus estados `<juzgado>_<fecha>.pdf` (suben un PDF por auto, o "Estado NNN.pdf"): no tienen prefijo y sus casos van por radicado. Solo páginas públicas; nunca endpoints internos.

Trampa: al probar en un git worktree separado, NO enlace `vendor/` con un symlink (el classmap de composer cargaría el `app/` del checkout principal); ejecute `composer install` dentro del worktree.

## Estructura

- `app/Dominio/`: lógica pura de dominio, sin I/O (sin base de datos, HTTP ni archivos).
- `app/Models/`: modelos Eloquent.
- `app/Policies/`: autorización.
- `app/Importacion/`: importación de casos desde archivos.
- `app/Recoleccion/`: recolector. `PlanificadorRecoleccion` (lotes, seguimientos de fuentes bloqueadas), `CorridaEstados` (estados por juzgado, cola `estados`) y `ColasEstados` (cola `prioritaria` y por radicado), `CanalCpnu` (un solo canal a CPNU, la prioritaria primero), `ConfirmacionContinua` (lote de cada hora, capacidad), `BarridoMatutino` (verificación de las 09:50, ventana 08:00-09:50), `FranjaProgramada`, `ResumenDiario` y `ReconciliadorCaso` (fachada de un caso) sobre `ReconciliadorCpnu` (+ `ConsultaCpnu`, `IdentidadInstancia`), `ReconciliadorPortal` y `RecalculadorFijacion`. `RefrescoSemanal` (refresco completo semanal por instancia; la revisión diaria es ligera: una consulta por radicado), `RevisionTardias` (de noche, con la capacidad libre de la confirmación, cada instancia lee su página de actuaciones cada 3 días: CPNU ordena por fecha de la actuación y una registrada tarde con fecha vieja queda debajo de la última conocida), `TurnoCargaInicial` y `CargaInicialEstados` (historial de un caso nuevo, cola `carga_inicial`, menor prioridad), `GeneradorPrefijos`, `ImportadorCatalogoPortal` y `EnriquecedorCatalogo` (catálogo de despachos y nombres de estados en el portal).
- `app/Fuentes/`: clientes de CPNU y del portal. `Cpnu/RitmoCpnu` (pausa adaptativa compartida) y `PausaCompartida` (una sola pausa entre todos los workers, CPNU y portal).
- Colas: `default` (correo), `recoleccion`, `prioritaria`, `estados`, `portal` y `carga_inicial`; cada una con su worker en cron (docs/runbook.md §8). El worker del portal atiende primero `portal-ventana` (`--queue=portal-ventana,portal`): en la ventana de la garantía (08:00-09:50 hábil) van ahí los casos sin revisión del portal desde las 08:00.

## Convenciones

- El código debe correr en PHP 8.2: no usar sintaxis ni funciones exclusivas de 8.3+ (p. ej. constantes tipadas en clases, `json_validate`).
- Secretos solo en `.env` (ignorado por git); `.env.example` no lleva valores reales.
- Las fechas se guardan en UTC (`app.timezone`) y se muestran en `America/Bogota` (`app.display_timezone`).
- Vocabulario: **Organización** = cliente de ProcesalIA (tenant). **Despacho judicial / juzgado** = autoridad que conoce el proceso. No usar "despacho" para el tenant.
- Radicado completo = exactamente 23 dígitos. **Caso** = `radicado_base` (21 primeros dígitos). **Instancia** = radicado completo + `cod_despacho`.
- Nunca subir al repositorio el listado de casos del dueño ni datos reales de clientes.
- No agregar dependencias nuevas sin justificarlo en el commit y avisar al dueño.
- Commits pequeños con prefijo `feat:`, `fix:`, `refactor:`, `test:`, `docs:` o `chore:`; una rama por tarea derivada de `main`.
- Roles (valores exactos): `superadmin`, `finanzas_plataforma`, `admin_organizacion`, `abogado`, `asistente`, `analista`, `finanzas`.
- Estados de organización: `pendiente_aprobacion`, `activa`, `suspendida`, `rechazada`.

## Documentación

- Diseño: [docs/superpowers/specs/2026-11-24-procesalia-design.md](docs/superpowers/specs/2026-11-24-procesalia-design.md)
- Planes: [docs/superpowers/plans/](docs/superpowers/plans/)
