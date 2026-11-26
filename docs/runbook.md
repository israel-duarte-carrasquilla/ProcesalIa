# Runbook de despliegue: ProcesalIA en Spaceship (cPanel)

Dominio: `solutiontech.lat` (único dominio del hosting). Aplicación: `https://procesalia.solutiontech.lat`.
Carpeta de la aplicación en el servidor: `~/procesalia` (el clon es solo de despliegue).

Servidor: git, ssh-keygen, PHP 8.2 (`/usr/local/bin/php`, el binario PHP 8.2 verificado en el servidor; úselo siempre en lugar de `php` a secas, que puede apuntar a otra versión), Node/npm. No hay Composer (el script lo instala en `~/bin/composer.phar`).

### Datos verificados en el primer despliegue (2026-11-24)

- Usuario/home: `/home/oroillznoi`. Las ejecuciones remotas por la herramienta MCP de Spaceship corren **sin `HOME` definido**: anteponga siempre `export HOME=/home/oroillznoi;`.
- Node/npm **no** están en el PATH por defecto: use `export PATH=/opt/alt/alt-nodejs22/root/usr/bin:$PATH` antes de `desplegar.sh`.
- La base de datos es **MariaDB** (no MySQL); `mysqldump` funciona pero avisa que está obsoleto (usar `mariadb-dump` en el futuro). Base y usuario: `oroillznoi_pcia` (la contraseña solo está en `~/procesalia/.env`).
- El subdominio se creó como dominio adicional con document root `~/procesalia.solutiontech.lat`; esa carpeta es un **enlace simbólico** a `~/procesalia/public`.
- Crons creados con la herramienta de cron de Spaceship (no en cPanel → Cron Jobs): `procesalia-schedule` y `procesalia-queue` (cada minuto) y `procesalia-respaldo-bd` (08:30 UTC = 03:30 Bogotá). Desde el Plan 2 se suma `procesalia-recoleccion` (sección 8). Todos se editan en esa misma herramienta.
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
- Opcionales del recolector: `FUENTES_RADICADO_CONTROL`, `FUENTES_SONDA_TIMEOUT`, `FUENTES_USER_AGENT`, `RECOLECCION_CRON`, `RECOLECCION_LOTE`, `RECOLECCION_MAX_WORKERS`, `RECOLECCION_MAX_DOCUMENTOS`, `RECOLECCION_MAX_VISTAS`, `BARRIDO_SEGUNDOS_POR_CASO` (sección 8.3), `AVISOS_POR_MINUTO`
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
7. En la herramienta de cron de Spaceship: edite `procesalia-queue` para que use `--queue=default` y cree `procesalia-recoleccion` con `flock` (líneas de la sección 8).
8. Validación de la Task 9 del plan (20 radicados elegidos con el dueño, `procesalia:recolectar {radicado}` a mano; funciona con los interruptores apagados). Anote cuánto tarda cada radicado.
9. Encienda los interruptores: `RECOLECCION_ACTIVA=true` y `FUENTES_AVISOS_ACTIVOS=true` en `.env`, y luego `/usr/local/bin/php ~/procesalia/artisan config:cache` (sin él, la configuración cacheada sigue con los valores viejos). Un incidente que siga abierto al encender los avisos se avisa con las reglas normales; los ya cerrados no envían correo.
10. Vigile `/plataforma/recolector` durante 2 días hábiles (corridas omitidas, novedades pendientes o agotadas, incidentes, trabajos fallidos, el barrido matutino y los lotes de seguimiento; sección 8.3).

## 8. Crons (herramienta de cron de Spaceship, no cPanel)

**El hosting ejecuta los crons cada 5 minutos como mínimo** (verificado 2026-11-25: una programación `* * * * *` queda en el crontab como `0,5,10,…` y la herramienta la marca `drifted`). Por eso:

- `scripts/cron-cada-minuto.sh` se lanza cada 5 minutos y corre `schedule:run` al inicio de cada uno de esos 5 minutos (con candado: nunca dos instancias). Así la sonda de fuentes y la bandeja de novedades siguen siendo por minuto.
- Los workers viven ~5 minutos (`--max-time=290`, sin `--stop-when-empty`) en lugar de salir al vaciarse la cola; `flock -n` evita dos del mismo tipo.

```
procesalia-schedule      */5 * * * * bash ~/procesalia/scripts/cron-cada-minuto.sh
procesalia-queue         */5 * * * * flock -n ~/procesalia/storage/framework/cache/queue-default.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=default --max-time=290 >> /dev/null 2>&1
procesalia-recoleccion   */5 * * * * flock -n ~/procesalia/storage/framework/cache/recoleccion.lock /usr/local/bin/php ~/procesalia/artisan queue:work --queue=recoleccion --max-time=290 --timeout=300 >> /dev/null 2>&1
procesalia-respaldo-bd   30 8 * * * bash ~/procesalia/scripts/respaldar-bd.sh >> ~/backups/respaldo.log 2>&1
```

(El nombre de la izquierda es el del cron en la herramienta; la línea a cargar es lo que sigue.)

**Dos workers.** Desde el Plan 2 hay dos colas: `default` (correos, avisos) y `recoleccion` (lotes del recolector, hasta 300 s cada uno). `procesalia-queue` atiende solo `default`; si atendiera todas, los lotes de recolección podrían frenar el correo.

**Sin apilarse.** Un lote dura hasta 300 s y el cron arranca un worker por minuto. `flock -n` evita que arranque otro worker de recolección mientras uno sigue vivo. Además, en el código, cada lote toma un puesto `recoleccion-worker-slot-{n}` (hasta `RECOLECCION_MAX_WORKERS`, 1 por defecto); si no hay puesto libre, vuelve a la cola en 60 s sin correr (puede esperar hasta 2 h; la primera excepción o el timeout lo marcan fallido).

La zona horaria del cron es irrelevante: Laravel guarda en UTC y muestra según `APP_DISPLAY_TIMEZONE`. El respaldo corre a las 08:30 UTC (03:30 Bogotá). Cree antes `~/backups` (`mkdir -p ~/backups`).

### 8.1 Cola y recolector

- El worker corre con `--max-time=50` cada minuto, pero un lote de recolección (`RecolectarLote`) puede tardar hasta 300 s. `DB_QUEUE_RETRY_AFTER` debe ser **mayor que 300** (por defecto 360 en `config/queue.php`); si es menor, el siguiente worker toma otra vez el mismo trabajo mientras corre. El lote falla a la primera excepción o timeout (`maxExceptions=1`): la siguiente pasada programada lo repite. Solo las esperas por puesto ocupado se reintentan (hasta 2 h).
- Los lotes van a la cola `recoleccion` (`RECOLECCION_COLA`), atendida por el segundo worker. Si a la hora siguiente aún quedan lotes de la corrida anterior en `jobs`, la corrida se omite y queda un `warning` en el log con la cantidad pendiente.
- `schedule:run` lanza cada minuto `procesalia:verificar-fuentes` (sondas a CPNU y al portal, 20 s por fuente sin reintentos) y `procesalia:despachar-novedades` (bandeja de salida), y `procesalia:recolectar` según `RECOLECCION_CRON` (cada hora, todos los días) en lotes de `RECOLECCION_LOTE` casos, **solo con `RECOLECCION_ACTIVA=true`**. No se borra nada automáticamente: revisiones, novedades e historial de cada caso se conservan completos (decisión del dueño 2026-11-25).
- Interruptores: con `FUENTES_AVISOS_ACTIVOS=false` el monitor sigue abriendo y cerrando incidentes pero no envía ni marca avisos; con `RECOLECCION_ACTIVA=false` tampoco se encola la recolección completa al cerrar un incidente. Tras cambiarlos, `config:cache`.
- Primera carga de un caso con mucho historial: por radicado y corrida se piden a lo sumo `RECOLECCION_MAX_DOCUMENTOS` (20) documentos de CPNU y `RECOLECCION_MAX_VISTAS` (20) vistas del portal; el resto se completa en las corridas siguientes.
- Caída: 5 sondas fallidas seguidas abren un incidente; 2 exitosas lo cierran y (con la recolección activa) encolan una recolección completa de esa fuente. Los correos de caída/restablecimiento salen solo en días hábiles de 07:00 a 19:00 (Bogotá), en tandas de `AVISOS_POR_MINUTO`.
- Recolección manual de un caso: `php artisan procesalia:recolectar {radicado} --fuente=ambas` (21 o 23 dígitos).
- Novedades que agotan 10 intentos quedan en el log como `critical`. También 10 errores internos seguidos de una sonda (falla nuestra, no de la Rama).
- Los correos de aviso comparten un "siguiente minuto libre" en la caché (`avisos-fuentes:siguiente-minuto-libre`): las tandas de distintos avisos nunca se solapan.
- Al cerrar un incidente se encola una recolección completa de la fuente, a lo sumo una cada 30 min por fuente.
- Los avisos se marcan y encolan en una sola transacción (exactamente una vez). Esto exige que la cola use la **misma** base de datos: no defina `DB_QUEUE_CONNECTION` apuntando a otra conexión ni active `after_commit` en `config/queue.php`.
- Si el log muestra corridas omitidas por lotes pendientes, revise la capacidad (sección 8.3) antes de cambiar `RECOLECCION_CRON`.

### 8.2 Verificación previa al despliegue (sondas)

Desde la Terminal del hosting, ambas deben responder **200** (con el radicado de control; por defecto el sintético de `config/fuentes.php`):

```
curl -s -o /dev/null -w '%{http_code} %{time_total}s\n' 'https://consultaprocesos.ramajudicial.gov.co:448/api/v2/Procesos/Consulta/NumeroRadicacion?numero=11001310300119000000000&SoloActivos=false&pagina=1'
curl -s -o /dev/null -w '%{http_code} %{time_total}s\n' 'https://publicacionesprocesales.ramajudicial.gov.co/web/publicaciones-procesales/search?q=11001310300119000000000&delta=20&start=1'
```

Si alguna devuelve 403 o 429, es posible que la Rama esté bloqueando la IP del hosting: no despliegue el monitor hasta aclararlo (abriría incidentes y enviaría avisos). El incidente guarda el último estado HTTP (`ultimo_http_status`).

### 8.3 Barrido matutino, lotes de seguimiento y capacidad

**Barrido matutino (requisito del dueño: todos los casos se consultan entre las 08:00 y las 09:00 de Bogotá, todos los días).**

- `procesalia:barrido-matutino` corre a las **08:00 de Bogotá** (`->timezone('America/Bogota')` en `routes/console.php`; 13:00 UTC) y encola lotes con **todos** los casos con seguimiento activo, en ambas fuentes, primero los que llevan más tiempo sin una consulta correcta (los nunca consultados van primero). No se omite por lotes pendientes. Solo con `RECOLECCION_ACTIVA=true`.
- La corrida de cada hora (`procesalia:recolectar`) **no corre en la hora de las 08:00 de Bogotá**, para no solaparse con el barrido.
- `procesalia:verificar-barrido` corre a las **09:00 de Bogotá**: cuenta, por fuente, los casos sin una revisión correcta (`ok` o `sin_cambios`) desde las 08:00. Si falta alguno, o si los casos no caben en una hora con el ritmo configurado, deja un **`critical`** en el log con conteos (nunca radicados). El resultado queda en la caché (`barrido-matutino:resultado`, sin tabla nueva) y se ve en `/plataforma/recolector`.
- Manual: `php artisan procesalia:barrido-matutino` (encola) y `php artisan procesalia:verificar-barrido` (imprime X de Y por fuente).

**Lotes de seguimiento (desde 2026-11-26).** El 2026-11-25 un lote con CPNU caída o en enfriamiento se consumía sin consultarla (151 de 167 casos quedaron sin datos de CPNU). Ahora:

- Si una fuente que el lote necesita está bloqueada (incidente abierto, o el enfriamiento `cpnu-limitado-hasta` tras un 403/429), el lote corre las demás fuentes y encola un **lote de seguimiento** con los mismos casos y **solo** esa fuente: disponible cuando vence el enfriamiento, o en **10 min** si hay incidente.
- Lo mismo con los casos que quedan sin CPNU por un límite a mitad del lote: el caso que recibió el 403 y los siguientes (los anteriores ya se consultaron).
- Sin duplicados: un caso con un seguimiento pendiente de esa fuente no se vuelve a encolar (clave `recoleccion-seguimiento:{fuente}:{caso}` en la caché). El seguimiento salta los casos que ya consultaron bien esa fuente desde el despacho original (p. ej. en la corrida de cada hora).
- Tope: **6 h desde el despacho original**. Al pasarlo, el seguimiento se abandona: `warning` en el log (vía `report()`, solo conteos) y una revisión `error` / `omitido` por caso.
- Los seguimientos se distinguen en `jobs` por el `displayName` `RecolectarLote:seguimiento:{fuente}`; **no** cuentan como "lotes pendientes" de la corrida de cada hora.
- Siguen valiendo el lock por caso y los puestos `recoleccion-worker-slot-{n}`.

**Capacidad (con el ritmo actual: `CPNU_PAUSA_MS=2500`, `RECOLECCION_LOTE=3`).**

```
t_caso  ≈ n_cpnu × (CPNU_PAUSA_MS/1000 + latencia_cpnu) + n_portal × (PORTAL_PAUSA_MS/1000 + latencia_portal)
        ≈ 3 × (2,5 + 0,5) s + 1 × (0,5 + 1) s ≈ 10 s      (búsqueda + actuaciones + documentos; detalle y sujetos una vez al día)
T       ≈ N × t_caso / W                                 (W = workers de recolección = 1)
casos que caben en 60 min = 3600 × W / t_caso ≈ 360
```

Ejemplo: 167 casos × 10 s / 1 worker ≈ **28 min** (56 lotes de 3). El worker se reinicia cada 5 min (`--max-time=290`) y puede perder hasta un ciclo si un lote termina después del siguiente cron: cuente con un margen de ~15 % (≈ 300 casos en la hora). Cada 403 de CPNU durante el barrido corre CPNU de los casos restantes al fin del enfriamiento (15 min); dos ráfagas pueden sacar el barrido de la hora, y la verificación de las 09:00 lo reporta. `BARRIDO_SEGUNDOS_POR_CASO` (10 por defecto) es el `t_caso` de la estimación: calíbrelo con la `duracion_ms` de las revisiones del barrido (suma de las dos fuentes por caso). Si la verificación reporta "no caben en una hora", aumente la capacidad antes de que falten casos.

**Workers durante el barrido: se deja `RECOLECCION_MAX_WORKERS=1`.** El cron `procesalia-recoleccion` usa `flock -n`, así que nunca hay más de un proceso de recolección: subir `RECOLECCION_MAX_WORKERS` a 2 no tiene efecto sin una segunda línea de cron, y con ella se duplicaría el ritmo contra CPNU, que es lo que dispara los 403 y el enfriamiento de 15 min. Con 167 casos sobra la hora con un worker. Si los casos crecen por encima de ~300, primero mida `t_caso`; luego evalúe con el dueño un segundo worker de recolección (cron aparte con otro `flock`) y `RECOLECCION_MAX_WORKERS=2`.

**En `/plataforma/recolector` (superadmin, sin radicados ni payloads):** trabajos fallidos de la cola `recoleccion` (conteo y hora del último fallo), el último barrido matutino (fecha, X de Y casos consultados por fuente, a tiempo o tarde, y aviso de capacidad) y los lotes de seguimiento pendientes por fuente (cuántos y cuándo queda disponible el próximo).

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
