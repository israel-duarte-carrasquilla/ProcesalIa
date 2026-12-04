# Runbook de despliegue: ProcesalIA en Spaceship (cPanel)

Dominio: `solutiontech.lat` (único dominio del hosting). Aplicación: `https://procesalia.solutiontech.lat`.
Carpeta de la aplicación en el servidor: `~/procesalia` (el clon es solo de despliegue).

Servidor: git, ssh-keygen, PHP 8.2 (`/usr/local/bin/php`, el binario PHP 8.2 verificado en el servidor; úselo siempre en lugar de `php` a secas, que puede apuntar a otra versión), Node/npm. No hay Composer (el script lo instala en `~/bin/composer.phar`).

### Datos verificados en el primer despliegue (2026-11-24)

- Usuario/home: `/home/oroillznoi`. Las ejecuciones remotas por la herramienta MCP de Spaceship corren **sin `HOME` definido**: anteponga siempre `export HOME=/home/oroillznoi;`.
- Node/npm **no** están en el PATH por defecto: use `export PATH=/opt/alt/alt-nodejs22/root/usr/bin:$PATH` antes de `desplegar.sh`.
- La base de datos es **MariaDB** (no MySQL); `mysqldump` funciona pero avisa que está obsoleto (usar `mariadb-dump` en el futuro). Base y usuario: `oroillznoi_pcia` (la contraseña solo está en `~/procesalia/.env`).
- El subdominio se creó como dominio adicional con document root `~/procesalia.solutiontech.lat`; esa carpeta es un **enlace simbólico** a `~/procesalia/public`.
- Crons creados con la herramienta de cron de Spaceship (no en cPanel → Cron Jobs): `procesalia-schedule` y `procesalia-queue` (cada minuto) y `procesalia-respaldo-bd` (08:30 UTC = 03:30 Bogotá). Desde el Plan 2 se suma `procesalia-recoleccion` y desde el Plan 2c `procesalia-estados` y `procesalia-prioritaria` (sección 8). Todos se editan en esa misma herramienta.
- Correo: Spacemail por SMTP (ver sección 6.1). Los puertos salientes 465 y 587 están verificados como abiertos.

Comando de despliegue usado:

```bash
export HOME=/home/oroillznoi PATH=/opt/alt/alt-nodejs22/root/usr/bin:$PATH
cd ~/procesalia && bash scripts/desplegar.sh main
```

## 1. Subdominio

En cPanel (Spaceship) use "Agregar subdominio": `procesalia.solutiontech.lat` con **document root** `procesalia/public` (es decir `~/procesalia/public`). Si Spaceship no permite elegir la carpeta, cree el subdominio y reemplace su carpeta vacía por un enlace simbólico: `rmdir ~/procesalia.solutiontech.lat && ln -s ~/procesalia/public ~/procesalia.solutiontech.lat`.

## 2. Puerto saliente 448

Advanced → Outgoing port management: debe existir la regla de **puerto saliente 448 TCP** (la requiere la recolección del Plan 2). Verifíquela antes de activar el recolector.

## 3. Base de datos MySQL

En cPanel → MySQL Databases: cree la base de datos, un usuario con contraseña robusta y asócielo con **todos los privilegios** sobre esa base. Anote los nombres completos (cPanel antepone el prefijo de la cuenta). Esos valores van solo en el `.env` del servidor.

## 4. Llave de despliegue (repositorio privado)

El repositorio es privado: el servidor clona por SSH con una llave de despliegue de solo lectura.

```bash
mkdir -p ~/.ssh && chmod 700 ~/.ssh
ssh-keygen -t ed25519 -f ~/.ssh/procesalia_deploy -N ""
ssh-keyscan github.com >> ~/.ssh/known_hosts
cat ~/.ssh/procesalia_deploy.pub    # copiar esta línea
cat >> ~/.ssh/config <<'CFG'
Host github-procesalia
  HostName github.com
  User git
  IdentityFile ~/.ssh/procesalia_deploy
  IdentitiesOnly yes
CFG
chmod 600 ~/.ssh/config ~/.ssh/procesalia_deploy
```

En GitHub: repositorio → Settings → Deploy keys → Add deploy key, pegue la clave pública y **deje desmarcado** "Allow write access".

## 5. Primera instalación

```bash
cd ~
git clone git@github-procesalia:israel-duarte-carrasquilla/procesalia.git procesalia
cd procesalia
cp .env.example .env
# editar .env con los valores de producción (sección 6); APP_KEY puede quedar vacío
bash scripts/desplegar.sh main --solo-dependencias   # instala Composer y vendor, sin tocar la app
/usr/local/bin/php artisan key:generate --force
bash scripts/desplegar.sh main                       # despliegue completo (assets, migraciones, cachés)
```

Luego, desde la Terminal de cPanel:

```bash
/usr/local/bin/php artisan procesalia:crear-superadmin correo@dominio.com
```

Importar el listado inicial: suba el archivo **fuera del repositorio** (por ejemplo `~/listado.md`), ejecute y borre el archivo después:

```bash
/usr/local/bin/php artisan procesalia:importar-listado ~/listado.md --por=correo@dominio.com
rm ~/listado.md
```

## 6. Variables del `.env` de producción (solo nombres)

- `APP_NAME`
- `APP_ENV` = `production`
- `APP_KEY` (se genera con `/usr/local/bin/php artisan key:generate`)
- `APP_DEBUG` = `false`
- `APP_URL` = `https://procesalia.solutiontech.lat`
- `APP_DISPLAY_TIMEZONE`
- `DB_CONNECTION` = `mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` (y `MAIL_SCHEME` si aplica)
- `QUEUE_CONNECTION` = `database`, `DB_QUEUE_RETRY_AFTER` = `360` (mayor que 300; ver sección 8.1)
- Interruptores del recolector (sección 7.1): `RECOLECCION_ACTIVA`, `FUENTES_AVISOS_ACTIVOS` (`false` hasta terminar la validación)
- Opcionales del recolector: `FUENTES_RADICADO_CONTROL`, `FUENTES_SONDA_TIMEOUT`, `FUENTES_USER_AGENT`, `RECOLECCION_LOTE`, `RECOLECCION_MAX_WORKERS`, `RECOLECCION_MAX_DOCUMENTOS`, `RECOLECCION_MAX_VISTAS`, `CPNU_PAUSA_MS`, `CPNU_PAUSA_MIN_MS`, `CPNU_RITMO_HORAS`, `CPNU_ENFRIAMIENTO_MIN`, `CONFIRMACION_SEGUNDOS_POR_CASO` (sección 8.3), `ESTADOS_COLA`, `PORTAL_COLA`, `AVISOS_POR_MINUTO`. `RECOLECCION_CRON`, `BARRIDO_SEGUNDOS_POR_CASO`, `CONFIRMACION_CADA_DIAS` y `ESTADO_TEXTO_DIAS` ya no se usan (Plan 2c): bórrelas del `.env`.
- `SESSION_DRIVER` = `database`, `SESSION_SECURE_COOKIE` = `true`
- `LOG_LEVEL` = `warning`

Nunca registre valores de estas variables en el repositorio, tickets ni chats. El `.env` no se versiona.

### 6.1 Correo (Spacemail)

Configuración en `.env` (todo menos la contraseña):

```
MAIL_MAILER=smtp
MAIL_HOST=mail.spacemail.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=procesalia@solutiontech.lat
MAIL_FROM_ADDRESS=procesalia@solutiontech.lat
MAIL_FROM_NAME="ProcesalIA"
```

Los puertos salientes 465 y 587 están verificados como abiertos en el hosting.

La contraseña del buzón la pone el dueño desde cPanel → Terminal, sin que quede en el historial ni en el chat. Primero copie `scripts/poner-clave-correo.php` a `~/bin/` (el script escribe `MAIL_PASSWORD` en `/home/oroillznoi/procesalia/.env`, la ruta del `.env` de producción, y fija permisos 0600). Luego:

```bash
read -rsp "Contraseña del buzón: " P; echo; printf '%s' "$P" | /usr/local/bin/php ~/bin/poner-clave-correo.php; unset P; cd ~/procesalia && /usr/local/bin/php artisan config:cache
```

La contraseña no puede contener comillas simples. Para verificar el envío:

```bash
cd ~/procesalia && /usr/local/bin/php artisan procesalia:probar-correo correo@ejemplo.com
```

## 6.2 Primeros usuarios

1. Apruebe primero las organizaciones pendientes (`pendiente_aprobacion` a `activa`): las invitaciones a organizaciones que no están activas se rechazan.
2. Invite al primer administrador desde `/plataforma/organizaciones/{id}/usuarios` (rol Administrador). Recibe un correo con un enlace (vigente 7 días) para definir su contraseña; si no llega, use «Reenviar invitación» (máximo una vez por minuto).

## 7. Despliegues posteriores

```bash
bash ~/procesalia/scripts/desplegar.sh          # rama main
```

El script (idempotente): se niega a correr sin `.env`; hace `git fetch` + `git reset --hard` (**descarta cualquier cambio local en el servidor**); instala Composer verificando su firma SHA-384 si falta; `composer install --no-dev`; `npm ci && npm run build`; pone la app en mantenimiento **al inicio** (antes de cambiar vendor y assets), limpia la caché de configuración, migra, cachea config/rutas/vistas y la levanta. Un bloqueo evita despliegues simultáneos.

Si falla **antes de iniciar** las migraciones, la app se levanta de nuevo. Si falla una vez iniciadas (incluso a medias), queda en mantenimiento a propósito: corrija y vuelva a ejecutar.

Si el hosting mata `npm ci`/`npm run build` por memoria (el script usa `NODE_OPTIONS=--max-old-space-size=512`, ajustable), compile los assets en otro equipo o CI y suba `public/build` al servidor.

### 7.1 Despliegue del Plan 2 (recolector), en este orden

1. **Respaldo**: `bash ~/procesalia/scripts/respaldar-bd.sh` (sección 9) y confirme el archivo en `~/backups`.
2. En `~/procesalia/.env`: `RECOLECCION_ACTIVA=false`, `FUENTES_AVISOS_ACTIVOS=false` y `DB_QUEUE_RETRY_AFTER=360`. Escriba los interruptores solo como `true` o `false` (valores como `off` o `no` se leen como verdadero). Con los interruptores apagados no corre la recolección programada ni salen correos de caída; el monitor sí sondea y guarda el historial de incidentes.
3. `/usr/local/bin/php -m | grep pcntl`: debe aparecer `pcntl` (sin él, `--timeout=300` del worker no puede cortar un lote colgado). `which flock`: debe existir (lo usa el cron de `recoleccion`).
4. Sondas con `curl` (sección 8.2): ambas deben dar 200.
5. `bash ~/procesalia/scripts/desplegar.sh main`: corre **11 migraciones nuevas**. Para deshacerlas haría falta `migrate:rollback --step=11`, que **destruye datos** (actuaciones, publicaciones, revisiones, incidentes); prefiera restaurar el respaldo del paso 1.
6. A mano: `/usr/local/bin/php ~/procesalia/artisan procesalia:verificar-fuentes`; debe imprimir `cpnu: ok` y `portal: ok`.
7. En la herramienta de cron de Spaceship: edite `procesalia-queue` para que use `--queue=default` y cree `procesalia-recoleccion` con `flock` (líneas de la sección 8). Desde el Plan 2c, cree también `procesalia-prioritaria` y `procesalia-estados`.
8. Validación de la Task 9 del plan (20 radicados elegidos con el dueño, `procesalia:recolectar {radicado}` a mano; funciona con los interruptores apagados). Anote cuánto tarda cada radicado.
9. Encienda los interruptores: `RECOLECCION_ACTIVA=true` y `FUENTES_AVISOS_ACTIVOS=true` en `.env`, y luego `/usr/local/bin/php ~/procesalia/artisan config:cache` (sin él, la configuración cacheada sigue con los valores viejos). Un incidente que siga abierto al encender los avisos se avisa con las reglas normales; los ya cerrados no envían correo.
10. Vigile `/plataforma/recolector` durante 2 días hábiles (novedades pendientes o agotadas, incidentes, trabajos fallidos, la verificación de las 09:50, el resumen diario por correo, la confirmación continua y los lotes de seguimiento; sección 8.3).

### 7.2 Despliegue del Plan 2c (estados por juzgado), en este orden

1. Respaldo: `bash ~/procesalia/scripts/respaldar-bd.sh`.
2. `/usr/local/bin/php -m` debe listar `pcntl`, `iconv` y `zlib` (smalot/pdfparser necesita las dos últimas).
3. En `.env`: mantener `RECOLECCION_ACTIVA=false`, `FUENTES_AVISOS_ACTIVOS=false`, `DB_QUEUE_RETRY_AFTER=360`, `CPNU_PAUSA_MS=5000`; borrar `RECOLECCION_CRON` y `BARRIDO_SEGUNDOS_POR_CASO`; agregar `CONFIRMACION_CADA_DIAS=1` y `CONFIRMACION_SEGUNDOS_POR_CASO=20` (la Tarea 11 los cambia: sección 7.3).
4. `bash ~/procesalia/scripts/desplegar.sh main`: corre 5 migraciones nuevas (`2026_12_02_000001`, `2026_12_03_000001` a `000004`).
5. Crear en Spaceship `procesalia-prioritaria` y `procesalia-estados` (líneas de la sección 8) **antes** de validar: la validación encola lotes.
6. Validación (Tarea 7 del plan): `php artisan procesalia:aprender-despachos`; luego `php artisan procesalia:corrida-estados --inline`. Con las colas vacías, comparar en `/plataforma/recolector` (corridas, por revisar, directorio) y en `estado_filas` contra la CPNU.
7. Solo con el OK del dueño: interruptores en `true`, `config:cache`, y vigilar dos días hábiles.

### 7.3 Despliegue de las Tareas 8 a 11 del Plan 2c (catálogo, registro con listas, historial inicial, revisión ligera)

1. Respaldo: `bash ~/procesalia/scripts/respaldar-bd.sh`. Interruptores `RECOLECCION_ACTIVA` y `FUENTES_AVISOS_ACTIVOS` siguen en `false`.
2. En `.env`: borrar `CONFIRMACION_CADA_DIAS` y `ESTADO_TEXTO_DIAS`; `CONFIRMACION_SEGUNDOS_POR_CASO=6`; agregar `CPNU_PAUSA_MIN_MS=1500`, `CPNU_RITMO_HORAS=2`, `PORTAL_COLA=portal`, `ESTADO_TEXTO_GUARDAR=true`, `CARGA_INICIAL_ACTIVA=true` (decisión del dueño: un caso nuevo baja su historial). Mantener `CPNU_PAUSA_MS=5000`.
3. Crear en Spaceship `procesalia-portal` y `procesalia-carga-inicial` (sección 8) **antes** de desplegar: un caso registrado por formulario encola su carga inicial aunque los interruptores estén apagados.
4. `bash ~/procesalia/scripts/desplegar.sh main`: corre 7 migraciones nuevas (`2026_12_04_000001` a `000004`, `2026_12_05_000001`, `2026_12_06_000001`, `2026_12_07_000001`).
5. Una sola vez: `procesalia:importar-catalogo-portal`; `procesalia:importar-catalogo-archivo ~/catalogo.csv` (el Excel del dueño guardado como CSV UTF-8, fuera del repositorio; borrarlo después); `procesalia:aprender-despachos`; `procesalia:generar-prefijos`. Luego `config:cache`.
6. Validación (Tarea 7): con las colas vacías, `procesalia:corrida-estados --inline`; comparar `/plataforma/recolector` y `estado_filas` contra la CPNU; registrar un caso de prueba por formulario para ver la carga inicial.
7. Solo con el OK del dueño: interruptores en `true`, `config:cache`, y vigilar dos días hábiles la pausa, la capacidad y la cobertura de 24 h.

## 8. Crons (herramienta de cron de Spaceship, no cPanel)

**El hosting ejecuta los crons cada 5 minutos como mínimo** (verificado 2026-11-25: una programación `* * * * *` queda en el crontab como `0,5,10,…` y la herramienta la marca `drifted`). Por eso:

- `scripts/cron-cada-minuto.sh` se lanza cada 5 minutos y corre `schedule:run` al inicio de cada uno de esos 5 minutos (con candado: nunca dos instancias). Así la sonda de fuentes y la bandeja de novedades siguen siendo por minuto.
- Los workers viven ~5 minutos (`--max-time=290`, sin `--stop-when-empty`) en lugar de salir al vaciarse la cola; `flock -n` evita dos del mismo tipo.

```
procesalia-schedule      */5 * * * * bash ~/procesalia/scripts/cron-cada-minuto.sh
procesalia-queue         */5 * * * * flock -n ~/procesalia/storage/framework/cache/queue-default.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=default --max-time=290 >> /dev/null 2>&1
procesalia-recoleccion   */5 * * * * flock -n ~/procesalia/storage/framework/cache/recoleccion.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=recoleccion --max-time=290 --timeout=300 >> /dev/null 2>&1
procesalia-prioritaria   */5 * * * * flock -n ~/procesalia/storage/framework/cache/prioritaria.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=prioritaria --max-time=290 --timeout=300 >> /dev/null 2>&1
procesalia-estados       */5 * * * * flock -n ~/procesalia/storage/framework/cache/estados.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=estados --max-time=290 --timeout=130 --memory=384 >> /dev/null 2>&1
procesalia-portal        */5 * * * * flock -n ~/procesalia/storage/framework/cache/portal.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=portal-ventana,portal --max-time=290 --timeout=300 >> /dev/null 2>&1
procesalia-carga-inicial */5 * * * * flock -n ~/procesalia/storage/framework/cache/carga-inicial.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=carga_inicial --max-time=290 --timeout=300 --memory=384 >> /dev/null 2>&1
procesalia-respaldo-bd   30 8 * * * bash ~/procesalia/scripts/respaldar-bd.sh >> ~/backups/respaldo.log 2>&1
```

(El nombre de la izquierda es el del cron en la herramienta; la línea a cargar es lo que sigue.)

**Un worker por cola.**

| Cron | Cola | Trabajos | Timeout del trabajo |
|---|---|---|---|
| `procesalia-queue` | `default` | correos, avisos | — |
| `procesalia-recoleccion` | `recoleccion` | lotes de confirmación continua, por radicado y de seguimiento (`RecolectarLote`) | 300 s |
| `procesalia-prioritaria` | `prioritaria` | casos que aparecieron en un estado (`RecolectarLote:prioritaria`) y sus seguimientos | 300 s |
| `procesalia-estados` | `estados` | un estado por juzgado (`DescargarEstadoDespacho`: búsqueda, PDF, lectura) | 120 s |
| `procesalia-portal` | `portal` | portal por radicado de los casos sin cobertura de estados, y el portal 1 a 1 de fines de semana y festivos (`RecolectarLote:portal`) y sus seguimientos; **sin** el canal de CPNU ni los puestos de recolección; pausa `PORTAL_PAUSA_MS` | 300 s |

`--timeout` del worker es un tope de respaldo (cada trabajo trae el suyo). `--memory=384` en `estados`: el lector de PDF sube `memory_limit` a 384 MB; con el tope por defecto (128 MB) el worker saldría tras cada PDF grande y la cola esperaría al siguiente cron. `DB_QUEUE_RETRY_AFTER` (360) debe seguir siendo mayor que el mayor timeout (300).

**Sin apilarse.** `flock -n` evita dos workers del mismo tipo: cada cron arranca uno cada 5 min y el anterior, si sigue vivo (un trabajo que empezó cerca de los 290 s puede durar hasta 300 s más), conserva el candado. En el código, cada lote de `recoleccion` toma además un puesto `recoleccion-worker-slot-{n}` (hasta `RECOLECCION_MAX_WORKERS`, 1 por defecto); si no hay puesto libre, vuelve a la cola en 60 s sin correr (puede esperar hasta 2 h; la primera excepción o el timeout lo marcan fallido). La cola `prioritaria` no usa esos puestos.

**Un solo canal a CPNU (lock `cpnu-canal`).** Hay dos workers que consultan CPNU (`recoleccion` y `prioritaria`), pero todo lote que le pide algo a CPNU toma el lock compartido `cpnu-canal` mientras corre: nunca hay dos lotes hablando con CPNU, así que `CPNU_PAUSA_MS` y el enfriamiento de 15 min tras un 403/429 (`cpnu-limitado-hasta`, también compartido) valen para las dos colas. Un lote solo de portal no toma el canal (los de la cola `portal` tampoco toman los puestos `recoleccion-worker-slot-{n}`). Prioridad:

- Un lote prioritario que encuentra el canal ocupado **espera** a que se libere (hasta 90 s, sigue reservado) y, si no llega, vuelve en 5 s.
- Un lote de `recoleccion` **no empieza**, y entre caso y caso **se detiene y cede el canal**, si hay un lote prioritario esperando: en `jobs`, cola `prioritaria`, disponible (ya pasó su `available_at`) desde hace menos de 10 min, o reservado (en curso o esperando el canal) desde hace menos de 10 min. Uno que todavía no está disponible no cuenta (el canal no queda ocioso). Los casos que le faltaban van en un lote nuevo, disponible en 30 s (con el mismo origen: el tope de 6 h no se reinicia). Así el prioritario espera a lo sumo lo que tarda el caso en curso.
- Un lote de `recoleccion` que no puede empezar (prioritaria esperando o canal ocupado) **no se libera en bucle**: deja una copia con 30 s de retraso (otro trabajo, con su propio `retryUntil`) y termina bien.
- Un prioritario disponible o reservado desde hace más de 10 min indica que su worker no corre: la recolección no se detiene por él. Revise el cron `procesalia-prioritaria`.
- El tiempo que cada lote tiene el canal se suma por hora (confirmación / otros) en la caché; la confirmación continua descuenta lo que usaron los demás la hora anterior (sección 8.3).

**Lotes que fallan.** Si un `RecolectarLote` falla (excepción, timeout o reintentos agotados), `failed()` vuelve a encolar en **5 min**, en la misma cola, los casos que no alcanzó (cada caso terminado queda anotado). El caso que corría cuando falló va en un **lote propio**: si es él quien rompe, no frena a los demás, y al tope solo se abandona él. Pasadas **6 h** desde el despacho original, se abandonan como un seguimiento agotado (`warning` y revisión `error`/`omitido` por caso y fuente). Los lotes prioritarios son de **3 casos** (3 × CPNU + portal caben con holgura en 300 s). `DescargarEstadoDespacho` es único por juzgado y día (2 h): una corrida no lo encola de nuevo mientras el anterior siga en cola o en curso.

**Contrapresión por radicado.** `ColasEstados::porRadicado` encola dos lotes por caso: CPNU (revisión ligera) en `recoleccion` y el portal en `portal`. No vuelve a encolar un caso cuyo lote sigue pendiente o en curso: la clave del caso (`lote-pendiente:por-radicado:{caso}` para CPNU, `lote-pendiente:portal:{caso}` para el portal, en la caché) dura hasta que el lote lo hace (o falla y lo reencola; tope de seguridad 7 h). Se eligió la clave por caso y no una consulta a `jobs` porque el payload no permite buscar por caso de forma barata.

**Cola prioritaria.** Un caso que aparece en un estado leído se reconcilia (CPNU y portal) y luego se resuelven sus filas de estado sin confirmar de los últimos 10 días (`ResolverFilaEstado`: por_revisar → automática o automática media). Esa resolución corre tras cualquier consulta correcta de CPNU del caso, también en la confirmación continua: una fila cuyo prioritario se abandonó se resuelve en la siguiente confirmación. Si CPNU está caída, da 502 o está en enfriamiento, el lote prioritario deja un **seguimiento en la cola prioritaria** (con su propia clave, `recoleccion-seguimiento:prioritaria:{fuente}:{caso}`, independiente de los seguimientos normales); un caso que otra corrida tiene tomado vuelve a la cola prioritaria en 30 s.

La zona horaria del cron es irrelevante: Laravel guarda en UTC y muestra según `APP_DISPLAY_TIMEZONE`. El respaldo corre a las 08:30 UTC (03:30 Bogotá). Cree antes `~/backups` (`mkdir -p ~/backups`).

### 8.1 Cola y recolector

- Cada worker vive ~290 s (`--max-time=290`) y un lote de recolección (`RecolectarLote`) puede tardar hasta 300 s. `DB_QUEUE_RETRY_AFTER` debe ser **mayor que 300** (por defecto 360 en `config/queue.php`); si es menor, el siguiente worker toma otra vez el mismo trabajo mientras corre. El lote falla a la primera excepción o timeout (`maxExceptions=1`) y `failed()` reencola en 5 min los casos que no alcanzó (sección 8). Solo las esperas por puesto ocupado se reintentan con `release` (hasta 2 h).
- Los lotes van a la cola `recoleccion` (`RECOLECCION_COLA`), `prioritaria` o `portal` (`PORTAL_COLA`), cada una con su worker.
- `schedule:run` lanza cada minuto `procesalia:verificar-fuentes` (sondas a CPNU y al portal, 20 s por fuente sin reintentos) y `procesalia:despachar-novedades` (bandeja de salida). La programación del recolector (corridas de estados, confirmación continua, verificación de las 09:50, resumen diario) está en la sección 8.3 y corre **solo con `RECOLECCION_ACTIVA=true`**. No se borra nada automáticamente: revisiones, novedades e historial de cada caso se conservan completos (decisión del dueño 2026-11-25).
- Interruptores: con `FUENTES_AVISOS_ACTIVOS=false` el monitor sigue abriendo y cerrando incidentes pero no envía ni marca avisos; con `RECOLECCION_ACTIVA=false` tampoco se encola la recolección completa al cerrar un incidente. Tras cambiarlos, `config:cache`.
- Primera carga de un caso con mucho historial: por radicado y corrida se piden a lo sumo `RECOLECCION_MAX_DOCUMENTOS` (20) documentos de CPNU y `RECOLECCION_MAX_VISTAS` (20) vistas del portal; el resto se completa en las corridas siguientes.
- Caída: 5 sondas fallidas seguidas abren un incidente; 2 exitosas lo cierran y (con la recolección activa) encolan una recolección completa de esa fuente. Los correos de caída/restablecimiento salen solo en días hábiles de 07:00 a 19:00 (Bogotá), en tandas de `AVISOS_POR_MINUTO`.
- Recolección manual de un caso: `php artisan procesalia:recolectar {radicado} --fuente=ambas` (21 o 23 dígitos). Sin radicado encola todos los casos (uso manual; se omite si quedan lotes de `recoleccion` en `jobs`). Ya no está programado.
- Novedades que agotan 10 intentos quedan en el log como `critical`. También 10 errores internos seguidos de una sonda (falla nuestra, no de la Rama).
- Los correos de aviso comparten un "siguiente minuto libre" en la caché (`avisos-fuentes:siguiente-minuto-libre`): las tandas de distintos avisos nunca se solapan.
- Al cerrar un incidente se encola una recolección completa de la fuente, a lo sumo una cada 30 min por fuente.
- Los avisos se marcan y encolan en una sola transacción (exactamente una vez). Esto exige que la cola use la **misma** base de datos: no defina `DB_QUEUE_CONNECTION` apuntando a otra conexión ni active `after_commit` en `config/queue.php`.

### 8.2 Verificación previa al despliegue (sondas)

Desde la Terminal del hosting, ambas deben responder **200** (con el radicado de control; por defecto el sintético de `config/fuentes.php`):

```
curl -s -o /dev/null -w '%{http_code} %{time_total}s\n' 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2/Procesos/Consulta/NumeroRadicacion?numero=11001310300119000000000&SoloActivos=false&pagina=1'
curl -s -o /dev/null -w '%{http_code} %{time_total}s\n' 'https://publicacionesprocesales.ramajudicial.gov.co/web/publicaciones-procesales/search?q=11001310300119000000000&delta=20&start=1'
```

Si alguna devuelve 403 o 429, es posible que la Rama esté bloqueando la IP del hosting: no despliegue el monitor hasta aclararlo (abriría incidentes y enviaría avisos). El incidente guarda el último estado HTTP (`ultimo_http_status`).

### 8.3 Programación, verificación de las 09:50, confirmación continua, capacidad y resumen diario

Todo en hora de Bogotá y **solo con `RECOLECCION_ACTIVA=true`** (el resumen diario, con `FUENTES_AVISOS_ACTIVOS=true`). Días hábiles según `CalendarioHabil` (lunes a viernes no festivos).

**Franjas de 10 minutos.** El cron del hosting llega cada 5 min y a veces tarde. Por eso ningún evento usa una hora exacta: cada uno se evalúa cada minuto y corre **la primera vez** que cae dentro de su franja `hh:mm`-`hh:mm+10` (Bogotá), **una sola vez por franja** (clave `franja:{evento}:{fecha hora}` con `Cache::add`). Un `schedule:run` a las 08:07 todavía hace la corrida de las 08:00; uno a las 08:08 ya no la repite. Si el comando falla, la franja se libera (`onFailure`) y un minuto siguiente de la misma franja lo reintenta.

| Comando | Cuándo | Qué hace |
|---|---|---|
| `procesalia:corrida-estados` | hábiles: franjas de las 07, 08, 09, 12, 14, 15, 16, 17 y 19:00; sábados, domingos y festivos: 09:00 | encola un `DescargarEstadoDespacho` por juzgado (cola `estados`); los casos que aparecen van a `prioritaria`; los juzgados sin prefijo, sin formato, fallidos o con prefijo viejo, y los radicados sin despacho, van por radicado: CPNU ligera en `recoleccion` y el portal en `portal` |
| `procesalia:verificar-barrido` | hábiles, 09:50 | verificación de la garantía (ventana 08:00-09:50, abajo) |
| `procesalia:confirmar-casos` | todos los días, cada hora a los :30 (después del respaldo por radicado de la corrida de la hora en punto) | confirmación continua (abajo): revisión ligera de CPNU; en fines de semana y festivos, además, el portal 1 a 1 de todos los casos en la cola `portal` |
| `procesalia:resumen-diario` | cada 5 min (envía una vez por día) | resumen por correo a los superadministradores (abajo) |

Ya no existen la recolección completa de cada hora (`RECOLECCION_CRON`) ni el barrido de todos los casos a las 08:00 (`procesalia:barrido-matutino`).

**Garantía de las 08:00-09:00 (requisito del dueño, días hábiles).** Las corridas de las 08 y 09 cubren cada caso por el estado de su juzgado; los casos sin un juzgado utilizable van por radicado. `procesalia:verificar-barrido` corre a las **09:50** (para ver también la corrida de las 09:00 y sus lotes por radicado) y cuenta en la ventana **08:00-09:50**:

- por juzgado, su resultado registrado en la ventana: estado leído, sin estado, prefijo sin resultados, sin formato, fallido; sin consultar (ninguna corrida registró nada en la ventana; un estado leído a las 07:05 no cuenta) o sin prefijo. Un estado leído en la ventana sigue contando aunque una corrida posterior falle;
- **cubiertos por estado**: casos cuyas instancias seguidas están todas en juzgados con el estado leído en la ventana (el caso aparece en él, o consta que no tuvo providencia), o cuya búsqueda respondió en la ventana que el juzgado no publicó estado ese día (con prefijo al día y **sin incidente del portal en la ventana**: durante un incidente, una búsqueda vacía no prueba nada y esos casos necesitan la revisión por radicado); y sin radicados sin despacho;
- **cola `portal-ventana`**: dentro de la ventana, las corridas mandan los casos por radicado que aún no tienen revisión del portal desde las 08:00 a la cola `portal-ventana`, que el worker del portal atiende antes que `portal` (lo que sobró de las 07:00 no los deja fuera). Si la búsqueda del portal de un caso se corta (red, timeout o 5xx), ese caso, solo él, se reintenta una vez, encolado en ese momento, a los 5 min (`ESPERA_REINTENTO_MIN`; dentro de la ventana, a más tardar a las 09:48), en `portal-ventana` si el reintento cae antes de las 09:50 y si no en `portal`, aunque el lote sea de la cola `prioritaria` o de carga inicial (nunca en `prioritaria`: no frena a CPNU); el resto del lote sigue normal (vale también fuera de la ventana). Desde el **segundo corte en el mismo lote** el portal se trata como con falla: ese caso y los siguientes van al seguimiento de 10 min (`ESPERA_INCIDENTE_MIN`). Un reintento que pasaría del tope de 6 h se omite (sin abandono: el caso ya tiene su revisión de error);
- **cubiertos por radicado**: el resto, con una revisión correcta (`ok` o `sin_cambios`) del **portal en la ventana** y de **CPNU del día** (desde las 12:00 del día anterior: CPNU va a lo sumo una vez al día por caso), o solo la de CPNU si el portal estuvo en incidente en algún momento de la ventana;
- **sin revisar**: los demás. Si hay alguno, deja un **`critical`** en el log con conteos (nunca radicados ni juzgados).

El resultado queda en la caché (`barrido-matutino:resultado`), se ve en `/plataforma/recolector` ("Verificación 08:00–09:50") y va en el resumen diario. Manual: `php artisan procesalia:verificar-barrido` (cuenta desde las 08:00 hasta la hora en que se corre). Solo cuenta los casos seguidos desde antes de las 08:00.

**Confirmación continua (`procesalia:confirmar-casos`, cada hora): revisión ligera de TODOS los casos cada día.** Decisión del dueño (2026-11-26): cada caso se revisa todos los días; revisar cada 2 días quedó descartado y `CONFIRMACION_CADA_DIAS` ya no existe. Encola en `recoleccion` lotes **solo de CPNU** con revisión ligera:

- **Revisión ligera**: una sola petición a CPNU por radicado (`NumeroRadicacion`). Si `fechaUltimaActuacion`, los procesos (`idProceso`, ni nuevos ni quitados) y la marca de privado son los guardados, el caso queda revisado (revisión `sin_cambios`, `modo = ligera`) sin más peticiones. Si algo cambió, la reconciliación completa de siempre para ese radicado.
- **Refresco semanal**: detalle, sujetos y **todas** las actuaciones (no solo hasta la última conocida: así aparecen los autos registrados tarde con fecha vieja), una vez por semana por instancia, repartido por id (día de Bogotá = id módulo 7; ~1/7 de las instancias cada día). Una instancia atrasada más de 8 días (o sin refresco y creada hace más de 8 días) se refresca en su siguiente revisión, y la confirmación pone esos casos primero en el lote.
- **Actuación reciente**: si la última actuación guardada es de los últimos 3 días (Bogotá), la ligera pide además las actuaciones nuevas (`actuacionesHasta(última conocida)`, sin detalle ni sujetos): un segundo auto registrado después con la misma fecha no cambia `fechaUltimaActuacion`. Una ligera sin cambios deja `instancias.ultima_revision_at` al día.
- Lo mismo vale para los lotes por radicado de las corridas de estados, pero **CPNU va a lo sumo una vez al día por caso**: el lote por radicado no incluye CPNU si el caso ya tuvo una consulta correcta de CPNU hoy (Bogotá) o en las últimas 20 h; el portal sí corre en cada corrida, en su cola. La verificación de las 09:50 acepta esa CPNU del día junto con el portal en la ventana. La **prioritaria** (un estado nombró el caso) siempre repite CPNU y pide las actuaciones nuevas aunque la fecha no cambie; la carga inicial y `procesalia:recolectar` siguen con el camino completo.
- **Día hábil**: `ceil(casos_activos / 24)` por hora, primero los que llevan más tiempo sin una consulta correcta de CPNU. El portal no va en la confirmación: lo cubren las corridas de estados y, para los casos sin cobertura de estados, los lotes por radicado de la cola `portal`.
- **Sábado, domingo o festivo**: verificación 1 a 1 de **todos** los casos, `ceil(casos_activos / 20)` por hora: CPNU ligera en `recoleccion` y el portal aparte en `portal` (sin el canal de CPNU), cada uno primero el más viejo en su fuente. La corrida de estados de las 09:00 corre además.
- Un caso encolado no se vuelve a encolar mientras su lote siga pendiente o en curso (clave `lote-pendiente:confirmacion:{caso}` o `lote-pendiente:portal:{caso}`, que el lote suelta al hacerlo).
- **Actuaciones registradas tarde (noche, lotes de las 01:30 a las 05:30 de Bogotá)**: CPNU ordena por fecha de la actuación, y una registrada tarde con fecha vieja queda debajo de la última conocida sin cambiar `fechaUltimaActuacion`. A cada instancia (no privada) le toca leer su página de actuaciones cada `RECOLECCION_DIAS_TARDIAS` días (3 por defecto; turno = id módulo 3 según el día de Bogotá). En esas horas, el caso de turno que entra a la confirmación va en un lote `tardias` (la lectura incluye la revisión ligera), y la capacidad que sobra (después de la confirmación y del atraso) lee los demás casos de turno, una vez por noche cada uno (clave `revision-tardias:leido:{día}:{caso}`), en rueda (clave `revision-tardias:cursor:{turno}`: si no alcanza, la siguiente noche del turno sigue donde quedó) y sin tomar los que siguen pendientes en un lote de confirmación de otra hora. Un seguimiento (fuente bloqueada) de esos lotes sigue leyendo la página y su uso del canal sí se descuenta como el de los demás seguimientos. Una actuación pendiente de documento sin fecha no baja la referencia de `actuacionesHasta`. Esos lotes cuentan como confirmación en el canal y en el atraso. El resultado muestra `tardias_encoladas` y `tardias_pendientes` (en /plataforma/recolector y en el comando); si a las 05:30 quedan casos sin leer, queda un warning con los conteos y esos casos esperan su próximo turno (el refresco semanal sigue de respaldo). Horas: `fuentes.confirmacion.horas_tardias`.
- El respaldo por radicado de las corridas de estados siempre va antes: se encola a la hora en punto y la confirmación a la media hora, y la confirmación descuenta su uso del canal.

**Ritmo adaptativo de CPNU (`RitmoCpnu`).** La pausa entre peticiones a CPNU (de cualquier worker: el estado está en la caché, claves `cpnu-ritmo` y `cpnu-ritmo:peticion`) empieza en `CPNU_PAUSA_MS`; por cada `CPNU_RITMO_HORAS` (2) seguidas sin 403/429 baja un 10 %, hasta `CPNU_PAUSA_MIN_MS` (1500; nunca mayor que `CPNU_PAUSA_MS`). Con un 403/429 sube de inmediato a `max(actual × 2, CPNU_PAUSA_MS)` (tope **20 s**, por el timeout de 300 s del lote) y además aplica el enfriamiento de 15 min; el descenso vuelve a contar desde ahí. Con 5000 ms de partida, el piso de 1500 ms se alcanza en ~24 h sin límites. Cambiar `CPNU_PAUSA_MS` (y `config:cache`) reinicia el ritmo en el nuevo valor. La pausa se aplica entre peticiones de casos distintos y de workers distintos, y en cada reintento; una falla de conexión también cuenta como petición (antes, la primera petición de cada caso no esperaba). El portal usa el mismo mecanismo con `PORTAL_PAUSA_MS` fija (clave `portal-ritmo:peticion`), compartida por los workers `estados`, `portal`, `prioritaria`, `carga_inicial` y `recoleccion`. El turno de cada petición se reserva de forma atómica (lock `{fuente}-ritmo:lock`): dos workers a la vez no pasan los dos la pausa. **La corrida de estados va primero en el portal**: mientras haya trabajos de `estados` esperando (disponibles, sin reservar, de menos de 10 min), los lotes de la cola `portal` no empiezan o se detienen entre casos (el resto va en un lote nuevo en 30 s) y la carga inicial lo intenta de nuevo en 30 s. **Presupuesto por lote**: un `RecolectarLote` no empieza otro caso pasados 240 s; los que faltan van en un lote nuevo (mismo propósito y cola).

**Capacidad (un solo canal a CPNU).**

```
t_caso    = promedio de duracion_ms de las revisiones LIGERAS correctas de CPNU de las últimas 24 h
            (incluye las que pasaron al camino completo y los refrescos semanales;
             con menos de 20: CONFIRMACION_SEGUNDOS_POR_CASO, 6 s por defecto)
usado     = segundos que la prioritaria, lo por radicado y los seguimientos tuvieron el canal la hora anterior
capacidad = floor(max(0, 3600 × 0,9 − usado) / t_caso)    casos por hora (10 % de margen por reinicios de workers)
necesarios = ceil(casos_activos / 24)    (20 en fines de semana y festivos)
atraso    = casos de lotes de confirmación aún en cola (lotes × RECOLECCION_LOTE)
encolados = max(0, min(necesarios, max(1, capacidad) − atraso))

capacidad estimada del ritmo = 86400 × 0,9 / ((pausa actual + latencia media de CPNU) / 1000)   casos por día
```

Una revisión ligera es una petición: con 5000 ms de pausa y ~1 s de latencia, ~6 s por caso ≈ **540 casos por hora ≈ 12 960 por día**; con la pausa en el piso (1500 ms), ~2,5 s ≈ **31 000 por día**. 7 000-10 000 casos activos (292-417 por hora) caben aun con la pausa de partida, si los lotes por radicado y la prioritaria no se comen el canal.

**Cómo leer los avisos.** Si `necesarios > capacidad`, cada hora queda en el log un **`warning`** "Confirmación continua: los casos no caben en la capacidad por hora…" con `casos`, `necesarios_por_hora`, `capacidad_por_hora`, `deficit_por_hora`, `segundos_por_caso` y `usado_otros_s`; el mayor déficit del día va en el resumen diario. Si quedan lotes de confirmación de horas anteriores en la cola, otro `warning` "…con atraso…" con `casos_en_cola`: los workers no dan abasto (revise que `procesalia-recoleccion` corra y los trabajos fallidos). Se encola igual la capacidad (nunca se omite en silencio); los más viejos van primero, así que ninguno queda atrás indefinidamente. `/plataforma/recolector` muestra el último lote, la pausa actual, la capacidad estimada y los **casos revisados en las últimas 24 h** (meta: 100 %) con el déficit; el resumen diario, lo mismo. Si el déficit persiste: revise los 403/429 en el log (la pausa sube y tarda en bajar), el tiempo del canal usado por los lotes por radicado y la prioritaria, y si hace falta baje `CPNU_PAUSA_MIN_MS` con cuidado.

**Lotes de seguimiento (desde 2026-11-26).** El 2026-11-25 un lote con CPNU caída o en enfriamiento se consumía sin consultarla (151 de 167 casos quedaron sin datos de CPNU). Ahora:

- Si una fuente que el lote necesita está bloqueada (incidente abierto, o el enfriamiento `cpnu-limitado-hasta` tras un 403/429), el lote corre las demás fuentes y encola un **lote de seguimiento** con los mismos casos y **solo** esa fuente: disponible cuando vence el enfriamiento, o en **10 min** si hay incidente.
- Lo mismo con los casos que quedan sin CPNU por un límite a mitad del lote: el caso que recibió el 403 y los siguientes (los anteriores ya se consultaron).
- Sin duplicados: un caso con un seguimiento pendiente de esa fuente no se vuelve a encolar (clave `recoleccion-seguimiento:{fuente}:{caso}` en la caché). El seguimiento salta los casos que ya consultaron bien esa fuente desde el despacho original (p. ej. en la confirmación continua).
- Tope: **6 h desde el despacho original**. Al pasarlo, el seguimiento se abandona: `warning` en el log (vía `report()`, solo conteos) y una revisión `error` / `omitido` por caso.
- Los seguimientos se distinguen en `jobs` por el `displayName` `RecolectarLote:seguimiento:{fuente}`; **no** cuentan como "lotes pendientes" (`procesalia:recolectar` manual, recolección completa tras un incidente). Los seguimientos de un lote prioritario van a la cola `prioritaria` (sección 8).
- Siguen valiendo el lock por caso y los puestos `recoleccion-worker-slot-{n}`.

**Resumen diario por correo (nunca en silencio).** `procesalia:resumen-diario` envía a los **superadministradores** un correo por día, solo con conteos: casos cubiertos o no en la ventana 08:00-09:50 (por estado y por radicado), juzgados con estado leído / sin estado / sin formato / sin prefijo / fallidos / sin consultar, el mayor déficit de capacidad del día, los **casos revisados en CPNU en las últimas 24 h** (de los activos; si faltan, es un problema con "Qué hacer"), la pausa actual de CPNU y la capacidad estimada del ritmo, y los trabajos fallidos desde el resumen anterior (colas `recoleccion`, `prioritaria`, `estados`, `carga_inicial` y `portal`). Cada problema trae una línea "Qué hacer"; el asunto dice "(requiere atención)" si hay alguno. El resumen de un día está listo a las 10:00 y sale en la primera ventana del horario de comunicaciones (días hábiles 07:00-19:00): el de un día hábil, ese día; el de un sábado, domingo o festivo, el siguiente día hábil a las 07:00. Una vez por día: el día se marca después de encolar el correo (si falla, se reintenta a los 5 min). Solo con `FUENTES_AVISOS_ACTIVOS=true` (apagado no se marca: sale al encenderlo).

**Cómo leer `/plataforma/recolector` (superadmin; nunca radicados, partes, organizaciones ni payloads).** De arriba abajo:

- **Fuentes**: disponible o caída desde cuándo, fallos y éxitos seguidos.
- **Novedades** pendientes y agotadas (agotadas > 0: revise el log `critical`).
- **Colas** (`default`, `recoleccion`, `estados`, `prioritaria`, `portal`): pendientes (incluye en curso y aún no disponibles), en curso, la **espera del más antiguo** disponible sin tomar y los **fallidos de las últimas 24 h**. Una espera de minutos que crece en una cola indica que su worker no corre (revise su cron con `flock`, sección 8); fallidos en `estados` o `prioritaria`, el log. **Canal de CPNU**: libre u "ocupado desde HH:MM (duración)"; ocupado más de ~6 min seguidos indica un lote atascado (el lock vence solo a los 330 s del timeout). Arriba sigue "Lotes de recolección en cola" (sin los seguimientos aún no disponibles).
- **Última corrida de estados** y tabla **Corridas de hoy** (una fila por corrida, hora de Bogotá): juzgados consultados; estados encontrados / leídos / incompletos; filas de radicados seguidos; casos a la cola prioritaria; juzgados sin formato, sin prefijo y con prefijo vencido; casos por radicado; juzgados con falla. Con la corrida en cola, los conteos de cada juzgado se suman a medida que terminan sus trabajos (recargue). Se guardan en la caché (`corridas-estados:ultima`, `corridas-estados:dia:{fecha}`, 48 h; sin tabla nueva). Leídos < encontrados o incompletos > 0: hay filas que pueden quedar por revisar; fallas > 0: el portal o la descarga fallaron y esos casos fueron por radicado.
- **Por revisar**: cuántas filas de `caso_publicacion` y de `estado_filas` siguen `por_revisar` y la edad de la más antigua. Es el indicador de "nada pendiente": debe tender a 0. Si alguna tiene más de 24 h la tarjeta se pone **ámbar** ("Hay N filas sin resolver hace más de 24 h; revisa…"): revise esas publicaciones en la ficha de cada caso y, si se repite en un juzgado, su estado en el directorio.
- **Capacidad de confirmación** (día hábil, el mismo cálculo de la sección de capacidad, en vivo): casos activos, meta (todos los casos cada día), necesarios por día (= casos activos), capacidad estimada por día (capacidad por hora × 24) con los segundos por caso de la revisión ligera, el **déficit por día** (rojo si > 0), la **pausa actual de CPNU** y la latencia media, la **capacidad estimada del ritmo** (86400 × 0,9 / (pausa + latencia)) y los **casos revisados en las últimas 24 h** con su % y déficit (ámbar si falta alguno).
- **Verificación 08:00–09:50**, **confirmación continua** (último lote), **lotes de seguimiento** por fuente y **trabajos de recolección fallidos** (cola `recoleccion`, total y último), como antes.
- **Directorio de juzgados (con casos seguidos)**: cuántos con prefijo al día, con prefijos alternos, sin prefijo, sin formato (vigente) y con prefijo vencido (sin estado leído en 3 días hábiles, o nunca), y la tabla paginada **Juzgados por atender** con nombre (dato público), estado, fecha del último estado y último intento. Nunca muestra radicados ni cuántos casos tiene cada juzgado. Sin prefijo: hasta que el directorio lo aprenda de una publicación (o se cargue a mano con `origen = manual`), sus casos van por radicado en cada corrida. Sin formato: su PDF no es de Justicia XXI; se reintenta y vence a los 7 días. Prefijo vencido: revise en el portal si el juzgado cambió el título de sus estados.
- **Revisiones** de las últimas 24 h e **historial de caídas**.

### 8.4 Catálogo de despachos y prefijos generados (Plan 2c, Tarea 8)

- **Catálogo** (`catalogo_despachos`, dato público, nunca se borra): `php artisan procesalia:importar-catalogo-portal` lee la portada pública del portal (unos 5.684 despachos; solo la página `/web/publicaciones-procesales/inicio`, nunca endpoints internos). Programado cada **domingo a las 03:00** (Bogotá) con `RECOLECCION_ACTIVA`. Lo que deja de aparecer queda `activo = 0`. Si la portada trae menos de `CATALOGO_MINIMO_DESPACHOS` (1.000), o menos del 80 % de los despachos activos del portal ya importados, no cambia nada, deja un `warning` en el log y el comando falla.
- **Archivo del dueño**: no hay librería de `.xlsx` en el proyecto (no se agregó dependencia). Abra el Excel, deje la hoja de juzgados y use *Guardar como → CSV UTF-8 (delimitado por comas)* (también sirve `;` o Windows-1252). Súbalo fuera del repositorio (p. ej. `~/catalogo.csv`) y corra `php artisan procesalia:importar-catalogo-archivo ~/catalogo.csv`. Solo completa departamento, municipio, distrito y circuito (y agrega los códigos que falten); omite notarías; **nunca** guarda juez, dirección, teléfono ni correo. Un código de 11 dígitos (Excel quitó el cero) se corrige solo. Borre el CSV después.
- **CPNU** agrega sola cada código real nuevo que ve (fuente `cpnu`).
- **Prefijos generados**: `procesalia:aprender-despachos` (06:00) y después `procesalia:generar-prefijos` (06:20, se detiene a las 06:50 o tras `GENERAR_PREFIJOS_MAX_BUSQUEDAS`, 300), cada día con `RECOLECCION_ACTIVA`. Para los juzgados seguidos sin prefijo (hasta `GENERAR_PREFIJOS_LIMITE`, 30, rotando; nunca los sin prefijo posible) prueba los candidatos del catálogo **activo** con la búsqueda exacta de los últimos 10 días hábiles (3 en los reintentos); el confirmado queda con `origen = generado`. Descarta todo candidato que otro código también produce (municipios repetidos entre departamentos) o que ya tiene otra fila del directorio, y el resultado subido por otro despacho. Tras `GENERAR_PREFIJOS_FALLOS_MAX` (3) fallos seguidos, el juzgado se reintenta solo una vez por semana. Con el portal en incidente no busca. Una falla de la búsqueda cuenta como intento fallido de ese juzgado (para la espera tras fallos) y la corrida sigue con el siguiente; tras 3 fallas seguidas (portal caído) se detiene y esas 3 no cuentan, pero quedan como probadas (caché) y la próxima corrida empieza por otros juzgados. También prueba los códigos confirmados al registrar casos (unánimes y vigentes) que aún no tienen fila en el directorio, con el nombre del catálogo: la fila se crea solo al confirmar un prefijo (si el nombre ya es de otra fila con otro código, lleva el código entre corchetes); el intento sin éxito queda en la caché.
- **Sin prefijo posible**: juzgados que titulan sus estados sin su nombre (`ESTADO 168 DE NOVIEMBRE 18 DEL 2026 (1).pdf`). Se marcan (`sin_prefijo_posible`) y salen aparte en el directorio de `/plataforma/recolector` y en la verificación de las 09:50; sus casos van por radicado (CPNU y portal) en cada corrida. Se limpia solo si después se aprende o genera un prefijo.
- El directorio vincula cada instancia a su juzgado por **código** (`despachos_portal.codigo`) y, si no, por nombre.

### 8.5 Juzgado confirmado al registrar un caso (Plan 2c, Tarea 9)

- Al registrar un caso uno a uno, el formulario preselecciona el juzgado de radicación (12 primeros dígitos del radicado, si está en el catálogo activo) y pregunta si el proceso sigue allí; si no, listas en cascada departamento → municipio → entidad → especialidad → despacho (con búsqueda por texto). Es opcional. Se guarda en `seguimientos.cod_despacho_confirmado` y `despacho_confirmado_at`.
- Las listas salen de `/casos/juzgados/*` (JSON, con sesión, organización activa y permiso de crear casos; 60 por minuto por usuario), solo del catálogo con `activo = 1`, en caché 6 h. Los importadores del catálogo y CPNU (código nuevo) renuevan la caché.
- Importación CSV: columna opcional `codigo_despacho` (o `cod_despacho`, `codigo_juzgado`). Un código que no está en el catálogo activo se omite con un aviso; el caso se importa igual.
- Recolector: un caso sin instancia todavía (o solo con instancias privadas sin nombre) cae en el juzgado del directorio con ese código, y su estado se busca antes de que CPNU responda (sigue también por radicado). Entre varias instancias candidatas de una fila de estado o publicación, el código confirmado desempata, solo si quien publicó es ese juzgado (prefijo del título → código del directorio). La confirmación vence cuando CPNU muestra una instancia nueva creada después de ella (salvo la primera carga del caso, 1 h). Si dos organizaciones confirman juzgados distintos para el mismo caso, no se usa ninguno.

### 8.6 Historial completo al registrar un caso (Plan 2c, Tarea 10)

- Registrar un caso sin historial (nuevo en la plataforma, o que ninguna organización siguió antes) lo anota en `cargas_iniciales` (una vez por caso). Corre UN caso a la vez (turno): el siguiente se encola cuando el anterior termina; `procesalia:carga-inicial` (cada 5 min, en el schedule) retoma el turno si quedó libre o estancado (45 min sin latido). Los registrados uno a uno por el formulario van primero.
- Cola propia `carga_inicial`, con su worker (cron nuevo):
  `procesalia-carga-inicial */5 * * * * flock -n ~/procesalia/storage/framework/cache/carga-inicial.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=carga_inicial --max-time=290 --timeout=300 --memory=384 >> /dev/null 2>&1`
- Prioridad menor: no toma el canal de CPNU si hay un lote prioritario o de recolección (confirmación, por radicado) esperando; lo intenta de nuevo a los 30 s sin soltar el turno. Su tiempo en el canal se anota aparte (no baja la capacidad de la confirmación).
- Pausa todos los días de 07:00 a 10:00 de Bogotá (corridas de estados y verificación de las 09:50).
- Interruptores: `CARGA_INICIAL_ACTIVA=false` la detiene (los casos quedan pendientes). `RECOLECCION_ACTIVA=false` (interruptor general) también, salvo los casos registrados uno a uno por el formulario, que corren igual. Se miran al encolar cada caso y al empezar cada trabajo y continuación.
- Fase completa: CPNU (instancias, actuaciones, documentos hasta el tope) y la búsqueda por radicado del portal (todas las páginas). Fase de estados: espera a que las dos fuentes respondan (cada 10 min, hasta 6 h), lee los estados del caso y guarda solo sus filas (`cargaInicial`). Tope por corrida: `CARGA_INICIAL_MAX_PDFS` (30) PDFs y `CARGA_INICIAL_PRESUPUESTO_S` (100 s); el resto sigue en una continuación a los `CARGA_INICIAL_ESPERA_S` (120 s), hasta 24 h.
- El atraso (casos con la carga inicial pendiente) se ve en `/plataforma/recolector` y en el resumen diario.
- Texto de los estados: se guarda comprimido (binario) en `publicaciones.estado_texto` para que un caso nuevo del mismo estado no lo vuelva a descargar. Se conserva **mientras el caso siga abierto** (decisión del dueño): mientras algún `caso_publicacion` lo ligue a un caso con un seguimiento activo (`activo_hasta` vacío o desde hoy). `procesalia:purgar-textos-estado` (04:00) borra el texto de las demás publicaciones, incluidas las que no aparecen en ningún caso seguido. `ESTADO_TEXTO_DIAS` ya no existe (bórrelo del `.env`). `ESTADO_TEXTO_GUARDAR=false` no lo guarda (se descarga cada vez). Un estado leído solo para un caso queda con `estado_lectura_parcial` y la corrida de estados lo completa desde el texto; uno más viejo que la ventana de la corrida queda parcial.
- Regla del radicado exacto: lo que trae la búsqueda por el radicado completo de un caso con una sola instancia seguida va a esa instancia si el título y el extracto no nombran otro juzgado (`caso_publicacion.asignacion_regla = radicado_exacto`). Al leer el estado, su encabezado la confirma, la pasa a la otra instancia que encaja o la baja a por revisar (el caso va a prioritaria; queda un warning en el log por si ya salió un aviso). Nunca se tocan `estado_pdf`, `cpnu` ni `manual`.

## 9. Respaldos y restauración

`scripts/respaldar-bd.sh` lee las credenciales de `.env` (sin imprimirlas), vuelca la base con `mysqldump` a `~/backups/procesalia-AAAAMMDD-HHMMSS.sql.gz` y borra respaldos de más de 14 días (`RETENCION_DIAS`). Descargue copias periódicas fuera del servidor.

Restaurar (reemplaza el contenido actual; ponga la app en mantenimiento):

```bash
cd ~/procesalia && /usr/local/bin/php artisan down
gunzip -c ~/backups/procesalia-FECHA.sql.gz | mysql -u USUARIO -p BASE   # pedirá la contraseña
/usr/local/bin/php artisan up
```

## 10. Revertir un despliegue

1. Identifique el commit anterior bueno: `git -C ~/procesalia log --oneline -10` (el clon es superficial, 50 commits).
2. Redespliegue ese commit: `bash ~/procesalia/scripts/desplegar.sh <sha-anterior>` (el script hace `fetch` y `reset --hard` a esa referencia).
3. Migraciones: el script **no** revierte la base. Si el despliegue malo añadió migraciones, antes de volver al código anterior ejecute `/usr/local/bin/php artisan migrate:rollback --step=N` con el código nuevo todavía presente, o restaure el respaldo de la sección 9. Un `migrate:rollback` que elimine columnas o tablas **destruye datos**; ante duda, restaure el respaldo.
4. Para volver a `main` después: `bash ~/procesalia/scripts/desplegar.sh main`.

## 11. Verificación

`curl -s -o /dev/null -w "%{http_code}" https://procesalia.solutiontech.lat/up` debe devolver `200`.
