# ProcesalIA — Documento de diseño (v1)

- **Fecha:** 2026-11-24
- **Estado:** borrador para aprobación
- **Origen:** conversación de diseño con el dueño del producto + revisión del sistema anterior
  ("Monitor de Estados", Python/WhatsApp) + dos pruebas de conexión ejecutadas desde el hosting real.

> Vocabulario. Para evitar la ambigüedad de la palabra "despacho":
> - **Organización** = el cliente de ProcesalIA (bufete, empresa o abogado independiente). Es el *tenant*.
> - **Despacho judicial** o **juzgado** = la autoridad que conoce del proceso (juzgado, tribunal, Corte).

---

## 1. Intención y por qué

El dueño del producto ya opera un monitor de publicaciones procesales para varios abogados
(cobrando $1.000 COP por caso al mes, mínimo $20.000). Ese sistema corre en un PC con Windows,
avisa por WhatsApp Web automatizado y tiene fallas conocidas:

1. **Pierde autos:** cuando un radicado tiene dos o más providencias el mismo día, solo se
   queda con una (`selected_item = items_sorted[0]` en `monitor_horario_publicaciones.py`).
2. **Mete estados de otro día:** decide si algo es "de hoy" buscando fechas dentro del texto;
   además usa la fecha de *subida* al portal, que no es la fecha de *fijación*.
3. **Mezcla instancias:** de CPNU toma solo el primer proceso (`procs[0]`) aunque un radicado
   pueda existir en varios despachos judiciales.
4. No es multiusuario, no está en la nube y no se puede vender a otras organizaciones.

**ProcesalIA** es la versión producto: una plataforma web en la nube, multi‑organización, que
vigila los procesos judiciales de cada organización en las fuentes públicas de la Rama Judicial,
guarda cada actuación y publicación de forma estructurada, avisa por correo y webhook, y expone
una **API** para que cada organización conecte sus propios sistemas. Se cobra por caso.

**Éxito** = un abogado nunca se entera tarde de un auto; ninguna providencia del día se pierde;
ningún estado de otro día aparece como nuevo; y una organización puede integrar su sistema
por API sin hablar con nosotros.

## 2. Objetivos, no objetivos y anti‑objetivos

**Objetivos (etapa 1)**
- Multi‑organización con aislamiento estricto de datos privados entre organizaciones.
- Usuarios con roles (sección 6.2); cada abogado ve solo los casos que tiene asignados.
- Recolección automática desde CPNU y el portal de Publicaciones Procesales, con **todas** las
  actuaciones y publicaciones del día, cada una con su despacho judicial emisor.
- Fecha de fijación del estado confiable (sección 6.5).
- Lector de providencias por reglas, sin IA externa (sección 6.6.1).
- Panel web, correo diario/inmediato y webhooks.
- API REST v1 con filtros por radicado y por rango de fechas.
- Cálculo mensual del cobro por organización (sin emitir factura DIAN todavía).
- Importar los casos actuales del dueño desde Excel/CSV. Cada cliente actual del dueño (cada grupo de su sistema anterior) pasa a ser **su propia organización**, con sus usuarios y su cobro.
- Alta de organizaciones de dos formas: (a) **registro propio** en la página, con aceptación de términos y política de datos, que queda *pendiente* hasta que un superadministrador la **aprueba manualmente**; (b) **creación directa** por el superadministrador tras cerrar una venta.

**No objetivos (etapa 1)** — quedan para etapas siguientes:
- WhatsApp (se hará con WhatsApp Business API oficial, no con WhatsApp Web automatizado).
- Identificación asistida de cédulas/NIT desde los PDF (etapa 2, ver 6.12).
- Facturación electrónica DIAN y pagos en línea (etapa 2, con proveedor autorizado).
- Almacenar los PDF: **nunca** se guardan; solo sus enlaces.

**Anti‑objetivos** — si pasa esto, fracasamos aunque "funcione":
- Que una organización vea un dato privado de otra (clientes, cédulas, asignaciones, notas).
- Que se reporte como "nuevo de hoy" algo de otro día, o que se omita una providencia del día.
- Que se asigne un PDF o una actuación al despacho judicial equivocado sin marcarlo.
- Que ProcesalIA sature los servidores de la Rama Judicial y nos bloqueen.
- Que se guarde una cédula/NIT sin confirmación humana o sin registro de quién la aprobó.

## 3. Restricciones

| Restricción | Detalle |
|---|---|
| Hosting | Spaceship, plan compartido "Web Essential" con cPanel. PHP 8.2.36, todas las extensiones de Laravel, `memory_limit` 1024M, `max_execution_time` 120 s (web), `proc_open/exec` disponibles. IP de salida 66.29.148.160 (EE. UU.). También ofrece Node.js y Python, que no usaremos para la app. |
| Red | Puerto saliente 448 **abierto por el dueño** el 2026-11-24 (regla en *Outgoing port management*). Sin él CPNU no funciona; documentarlo en el runbook. |
| URL | Subdominio **`procesalia.solutiontech.lat`** (decisión del dueño). La API queda en `https://procesalia.solutiontech.lat/api/v1`. |
| Fuentes | Públicas y sin API oficial documentada. Pueden cambiar sin aviso. |
| Legal | Ley 1581 de 2012 (habeas data): cédulas/NIT y nombres son datos personales. |
| Secretos | Siempre en `.env` del servidor, fuera del repositorio. Nunca en el código. |
| Datos del sistema anterior | El ZIP de respaldo contiene datos reales de clientes y chats: **no** se sube al repositorio. |

## 4. Lo que sabemos de las fuentes (verificado 2026-11-24 desde el hosting)

### 4.1 CPNU — Consulta de Procesos Nacional Unificada (JSON, puerto 448)

Base: `https://consultaprocesos.ramajudicial.gov.co:448/api/v2`. Respuestas en 0,2–0,3 s.

| Endpoint | Campos útiles |
|---|---|
| `GET /Procesos/Consulta/NumeroRadicacion?numero={rad}&SoloActivos=false&pagina=1` | `procesos[]`: `idProceso`, `idConexion`, `llaveProceso`, `fechaProceso`, `fechaUltimaActuacion`, `despacho`, `departamento`, `sujetosProcesales` (texto), `esPrivado`. **Puede traer varios procesos** (instancias). Paginado. |
| `GET /Proceso/Detalle/{idProceso}` | `codDespachoCompleto` (12 dígitos), `despacho`, `ponente`, `tipoProceso`, `claseProceso`, `subclaseProceso`, `recurso`, `ubicacion`, `ultimaActualizacion` (fecha y hora). |
| `GET /Proceso/Sujetos/{idProceso}?pagina=1` | `idRegSujeto`, `tipoSujeto` (p. ej. "Demandante/accionante", "Defensor Privado", "Tercero Vinculado"), `esEmplazado`, `identificacion` (**existe, pero vino `null`**), `nombreRazonSocial` (con saltos de línea y tabs que hay que normalizar). |
| `GET /Proceso/Actuaciones/{idProceso}?pagina=N` | `idRegActuacion` (único), `consActuacion`, `fechaActuacion`, `actuacion`, `anotacion`, `fechaInicial`, `fechaFinal`, `fechaRegistro`, `conDocumentos`, `cant`. **40 por página, orden descendente** (el caso de prueba tenía 126 en 4 páginas). |
| `GET /Proceso/Documentos/{idProceso}` | Devolvió 404 "No se encontraron documentos". No se usa en etapa 1. |

Observaciones clave del caso de prueba:
- Existe la actuación **"Fijacion Estado"** con `fechaInicial = fechaFinal = día de fijación` y
  `conDocumentos=false`. Los autos incluidos en ese estado comparten su **`fechaRegistro`**.
  Ejemplo: dos "Auto Ordena" con `fechaRegistro` 16‑may y dos "Fijacion Estado" del 19‑may.
- Los términos vienen en `fechaInicial`/`fechaFinal` (p. ej. "Fijación En Lista (5) Dias":
  18‑dic‑2024 → 15‑ene‑2025). Ojo: el "Auto Fija Fecha" también trae `fechaInicial/Final`,
  que ahí coinciden con la fijación, no con un plazo.
- La fecha/hora de **audiencia** solo aparece en el texto de la `anotacion`
  ("Fíjese el día CUATRO (04) DE AGOSTO … A LAS 09:00 A.M.").


**Actualización 2026-11-25 (verificado desde el hosting):**
- CPNU entrega los documentos de cada actuación: `GET /Proceso/DocumentosActuacion/{idRegActuacion}` (lista con `idRegDocumento, nombre, descripcion, tipo, fechaCarga`) y el PDF en `GET /Descarga/Documento/{idRegDocumento}` (`application/pdf`). Es la fuente preferida del vínculo PDF↔actuación (seguro); el portal complementa (número de estado, fecha de fijación, actuaciones sin documento en CPNU).
- Procesos privados en CPNU aparecen con el texto `--- [ PROCESO PRIVADO ] ---`.
- Portal: paginación con `delta` y `start` (`start=1,2,...` = número de página); cada resultado `li.list-group-item` contiene `h4 > a` (título y enlace de vista), `h6` (autor y "el día dd-mmm-yyyy H:MM") y `h6.search-document-content` (extracto); el total aparece como "N resultados". Una búsqueda genérica (p. ej. "ESTADO") puede tardar más de 60 s: siempre buscar por radicado.
- Disponibilidad (decisión del dueño): verificación cada minuto, caída confirmada a los 5 minutos, avisos a todos los usuarios activos solo en días hábiles 07:00–19:00, historial de caídas con duración.
- User-Agent (decisión 2026-11-25): se usa el User-Agent honesto de ProcesalIA (`ProcesalIA/1.0 (+https://procesalia.solutiontech.lat)`), configurable con `FUENTES_USER_AGENT`. Solo se cambia si la Rama Judicial lo bloquea.

### 4.2 Portal de Publicaciones Procesales (Liferay, HTML)

Búsqueda: `https://publicacionesprocesales.ramajudicial.gov.co/web/publicaciones-procesales/search?q={rad}&delta=N`.
Respuesta en 1,2–1,7 s (una vez tardó 26 s).

- Es un **buscador de texto completo sobre PDF**: encuentra el radicado dentro del contenido.
  Por eso también devuelve la lista de estados del juzgado (que menciona muchos radicados).
- Cada resultado (`li.list-group-item`) trae: título (nombre del archivo), autor
  ("Por <nombre del funcionario>"), **fecha y hora de subida** ("el día 18-may-2026 9:17"),
  fragmento de texto del PDF (incluye el nombre del juzgado) y enlace a la vista
  (`find_file_entry?...&fileEntryId=...`).
- La vista contiene el enlace al PDF: `/documents/{grupo}/{carpeta}/{archivo}.pdf/{uuid}?version=...`.
- Los parámetros `sort`, `modified`, `modifiedFrom/To` **no tienen efecto**; el orden de
  resultados cambia entre llamadas. Hay que recorrer todas las páginas y filtrar nosotros.
- Los estados se llaman como `ESTADO 047 juzgado de circuito - familia 001 barranquilla_19-05-2026.pdf`:
  **número de estado** y **fecha de fijación** están en el nombre. Los autos del mismo estado
  se suben **a la misma hora exacta** que el estado (p. ej. todos a las 18‑may 9:17).
- La fecha de subida **no es** la fecha de fijación (estado 047 subido 18‑may, fijado 19‑may).

## 5. Enfoques considerados

| Enfoque | A favor | En contra | Decisión |
|---|---|---|---|
| **A. Laravel (PHP) + MySQL en el cPanel actual** | Nativo del hosting compartido; cron + cola en base de datos funcionan sin procesos permanentes; autenticación, colas, correo, API y migraciones incluidos; despliegue desde GitHub. | Reescribir en PHP ~200 líneas útiles de consulta del sistema anterior. Hosting compartido limita el volumen. | **Elegido** por el dueño. El recolector queda aislado (módulo `Recoleccion`) para moverlo a un VPS si el volumen crece. |
| B. Django (Python) en cPanel vía Passenger | Reutiliza el lenguaje del sistema anterior. | En plan compartido, Passenger/Python tiene reinicios y límites de memoria más duros; se reutiliza poco código real. | Descartado. |
| C. VPS propio (US$6–12/mes) | Control y potencia; procesos permanentes. | El dueño administra servidor, seguridad y respaldos. | Para cuando el volumen lo justifique. |

## 6. Diseño

### 6.1 Arquitectura general

```
                ┌───────────────── ProcesalIA (Laravel 12, PHP 8.2, MySQL) ─────────────────┐
 Navegador ───▶ │  Web (Blade)  ──▶  Dominio (casos, seguimientos, roles, cobro)  ◀── API v1 │ ◀── Sistemas de
                │                         ▲                    │                            │     cada organización
                │   Scheduler (cron 1/min)│                    ▼                            │
                │   ├─ Recoleccion: CPNU + Portal  ──▶  Novedades  ──▶ Notificaciones ──────┼──▶ Correo / Webhooks
                │   └─ Cola (driver database, procesada por cron)                           │
                └───────────────────────────────────────────────────────────────────────────┘
```

Módulos (una responsabilidad cada uno, lógica separada de I/O para poder probarla):
- `Fuentes/Cpnu` y `Fuentes/Portal`: **solo** I/O y traducción de respuestas a objetos simples.
- `Recoleccion`: decide qué consultar y cuándo; reconcilia lo recibido con la base (sin HTTP adentro).
- `Fijacion`: reglas puras para calcular la fecha de fijación (6.5). 100 % probadas con fixtures.
- `Novedades`: detecta lo nuevo y emite eventos de dominio.
- `Notificaciones`: correo y webhooks a partir de eventos.
- `Cobro`: cálculo mensual puro a partir de días‑caso y uso de API.
- `Calendario`: días hábiles de Colombia (festivos calculados por algoritmo, Ley 51 de 1983 + Pascua), no tablas fijas por año.

### 6.2 Organizaciones, roles y visibilidad

Base de datos única; las tablas privadas llevan `organizacion_id` y se filtran con un *global
scope* obligatorio + *policies*. Los datos judiciales públicos (casos, instancias, actuaciones,
publicaciones, sujetos) son **compartidos**: si dos organizaciones siguen el mismo radicado se
consulta una sola vez. Lo que cada organización agrega (clientes, representación, asignaciones,
confirmaciones) es privado.

| Rol | Ámbito | Puede |
|---|---|---|
| Superadministrador | Plataforma | Aprobar/rechazar registros pendientes, crear/suspender organizaciones, ver salud del sistema y del recolector. **No** ve datos privados de organizaciones salvo "modo soporte" explícito, temporal y auditado. |
| Finanzas ProcesalIA | Plataforma | Ver cortes de cobro de todas las organizaciones, cartera y pagos. Sin acceso a casos. |
| Administrador de la organización | Organización | Usuarios y roles, clientes, casos, asignaciones, claves de API, webhooks, configuración de avisos. Ve todos los casos de su organización. |
| Abogado | Organización | Agregar casos (quedan asignados a él), ver **solo casos asignados**, confirmar audiencias e identificaciones. |
| Asistente / Consulta | Organización | Solo lectura de los casos asignados a él. |
| Analista de datos | Organización | Lectura de **todos** los casos de la organización en tableros y exportes CSV/Excel; clave de API de solo lectura. No modifica nada. |
| Finanzas (organización) | Organización | Plan, consumo del mes, cortes de cobro y pagos. **No** ve el contenido de los casos. |

Reglas: un caso puede tener varios abogados asignados; un usuario pertenece a una sola
organización (etapa 1); todo cambio de rol, asignación o dato personal queda en `auditoria`.

### 6.3 Modelo de datos (principal)

**Públicos (compartidos)**

- `casos`: `id`, `radicado_base` CHAR(21) **único** (los 21 primeros dígitos), timestamps. Agrupa todas
  las terminaciones (dos últimos dígitos: recursos / segunda instancia) de un mismo proceso.
  Plan 2: `solo_portal` (bool; algún radicado seguido no aparece en CPNU y se vigila solo en el
  portal; la ficha lo avisa) y `fijacion_recalculada_at` (último recálculo completo de fechas de
  fijación del caso, a lo sumo uno cada 24 h salvo novedades).
- `instancias`: un proceso del caso en un despacho judicial. `caso_id`, `radicado` CHAR(23) (completo,
  con su terminación), `cpnu_id_proceso` (único),
  `cpnu_id_conexion`, `cod_despacho` CHAR(12), `despacho_nombre`, `ciudad`, `departamento`,
  `ponente`, `tipo_proceso`, `clase_proceso`, `subclase_proceso`, `fecha_proceso`, `es_privado`,
  `estado_proceso` (`activo|terminado|archivado|desconocido`) + `estado_proceso_origen`,
  `fuente_ultima_actualizacion` (de CPNU), `ultima_revision_at`, `ultima_actuacion_fecha`,
  `solo_portal` (la terminación dejó de aparecer en CPNU), `detalle_revisado_at` (Detalle/Sujetos
  se refrescan una vez al día).
  Restricción única adicional: (`radicado`, `cod_despacho`). Identidad = **radicado completo + despacho**.
- `sujetos`: `instancia_id`, `cpnu_id_reg_sujeto` (único), `tipo_sujeto`, `nombre`,
  `nombre_normalizado` (sin tildes, espacios colapsados, mayúsculas), `es_emplazado`,
  `identificacion_fuente` (lo que traiga CPNU, normalmente null).
- `actuaciones`: `instancia_id`, `cpnu_id_reg_actuacion` (único), `cons_actuacion`,
  `fecha_actuacion`, `nombre`, `anotacion`, `fecha_inicial`, `fecha_final`, `fecha_registro`,
  `con_documentos`, `es_fijacion_estado`, `fecha_fijacion`, `fecha_fijacion_origen`
  (`cpnu_fijacion|portal_estado|por_confirmar|propia`), `fecha_fijacion_ambigua`, `numero_estado`,
  `termino_inicio`, `termino_fin`, `documentos_revisados_at`, `documentos_intentos` (reintento de
  documentos de CPNU, máx. 3, cada 6 h), `vista_primera_vez_at`, `actualizada_at`.
- `documentos`: documentos de una actuación en CPNU. `actuacion_id`, `cpnu_id_reg_documento` (único),
  `nombre`, `descripcion`, `tipo`, `fecha_carga`, `url_descarga`.
- `publicaciones`: PDF del portal (solo metadatos y enlaces), **global**: un mismo estado lista
  muchos casos, así que no lleva `caso_id` ni `instancia_id`. `portal_file_entry_id` (único),
  `titulo`, `tipo` (`estado|providencia|otro`), `numero_estado`, `fecha_fijacion` (del nombre del
  estado), `subida_at` (UTC), `subida_por`, `url_vista`, `url_pdf`, `url_pdf_intentos` y
  `url_pdf_intentado_at` (reintento del enlace al PDF, máx. 5, cada 6 h), `extracto`,
  `vista_primera_vez_at`.
- `caso_publicacion`: pivote publicación ↔ caso, único (`publicacion_id`, `caso_id`). `instancia_id`
  (nullable = sin asignar) y `asignacion` (`automatica|por_revisar`). Una fila nueva emite
  `PublicacionNueva` para ese caso.
- `actuacion_publicacion`: vínculo PDF ↔ actuación, único (`actuacion_id`, `publicacion_id`),
  `confianza` (`alta|por_revisar`).
- `audiencias_detectadas`: `actuacion_id`, `fecha_hora`, `texto_origen` (detección por patrones
  sobre la anotación; ver 6.6).
- `revisiones`: bitácora del recolector, una fila por caso, fuente y corrida: `fuente`
  (`cpnu|portal`; `fijacion` para errores del recálculo de fechas), `caso_id`, `inicio`,
  `duracion_ms`, `resultado` (`ok` = hubo novedades, `sin_cambios`, `error` = falló la búsqueda
  o hubo un error interno), `error_tipo` (`red|http|formato` de la fuente, `interno` = falla
  nuestra, `secundario` = falló algo después de la búsqueda (detalle, sujetos, actuaciones,
  documentos, PDF) con `resultado` ok/sin_cambios, `aviso` = observación sin falla),
  `error_mensaje` (≤ 500). Las revisiones **no** abren ni cierran incidentes: solo las sondas.
  Se conservan siempre (decisión del dueño 2026-11-25: historial completo; un caso puede durar años).
- `novedades_pendientes`: bandeja de salida transaccional de eventos (`InstanciaNueva`,
  `ActuacionNueva`, `PublicacionNueva`, `ActuacionActualizada`). `tipo`, `payload` (JSON, incluye
  `cargaInicial` en actuaciones y publicaciones), `created_at`, `despachada_at`, `reclamada_at`,
  `intentos` (máx. 10), `ultimo_error`. Se escribe en la misma transacción que la fila nueva;
  entrega al menos una vez. Las despachadas se conservan (historial de avisos).
- `incidentes_fuente`: historial de caídas. `fuente`, `inicio_at` (primer fallo), `fin_at`
  (primer éxito; null mientras dure), `duracion_segundos`, `ultimo_error`, `ultimo_http_status`,
  `aviso_caida_at`, `aviso_restablecimiento_at`, `usuarios_avisados`,
  `usuarios_avisados_restablecimiento`, `restablecimiento_omitido`.
- `estado_fuentes`: una fila por fuente con las rachas del monitor. `fallos_consecutivos`,
  `exitos_consecutivos`, `primer_fallo_at`, `primer_exito_at`, `ultimo_ok_at`, `ultimo_fallo_at`,
  `ultimo_error`, `incidente_abierto_id`, `errores_internos_consecutivos`.

**Privados (por organización)**

- `organizaciones`: `nombre`, `nit`, `plan`, `estado` (`pendiente_aprobacion|activa|suspendida|rechazada`), `origen` (`registro|superadmin`), `aprobada_por`, `aprobada_at`, `terminos_version_aceptada`, `terminos_aceptados_at`, `correo_facturacion`, timestamps. Una organización `pendiente_aprobacion` no puede agregar casos ni usar la API.
- `usuarios`: `organizacion_id` (null para roles de plataforma), `rol`, `nombre`, `email`, contraseña, 2FA opcional.
- `seguimientos`: el caso que sigue una organización. `organizacion_id`, `caso_id`, `alias`,
  `activo_desde`, `activo_hasta`, `creado_por`. Único (`organizacion_id`, `caso_id`).
  Es la unidad de **cobro**.
- `asignaciones`: (`seguimiento_id`, `usuario_id`).
- `clientes`: `organizacion_id`, `nombre`, `tipo_identificacion`, `numero_identificacion`
  (**cifrado**), `numero_identificacion_hash` (índice ciego para búsqueda exacta), `email`.
- `representaciones`: a quién representa la organización en cada caso. `seguimiento_id`,
  `cliente_id`, `sujeto_id` (nullable), `calidad` (demandante, demandado, acreedor…),
  `origen` (`manual|coincidencia_sugerida`), `confirmado_por`, `confirmado_at`.
- `audiencias_confirmadas`: confirmación por organización de una audiencia detectada.
- `webhooks`, `webhook_entregas`, `uso_api` (por organización, clave y mes),
  `cortes_cobro`, `auditoria`, `notificaciones_enviadas` (deduplicación de avisos).
- Claves de API: `personal_access_tokens` de Laravel Sanctum, con habilidades `lectura` / `escritura`.

### 6.4 Recolector

**Calendario (Plan 2c, decisión del dueño 2026-11-26; hora de Bogotá).**
- Días hábiles: corrida de **estados por juzgado** a las 07, 08, 09, 12, 14, 15, 16, 17 y 19. Cada
  juzgado con casos seguidos baja su estado del día (PDF); los casos que aparecen se reconcilian en la
  cola **prioritaria**. Los casos sin juzgado utilizable se revisan por radicado. Las corridas de las
  08 y 09 garantizan que todo caso esté revisado entre las 08:00 y las 09:00 (verificación a las 09:50
  sobre la ventana 08:00-09:50; resumen diario por correo a los superadministradores).
- Cada evento corre una vez dentro de una franja de 10 min (un cron atrasado no pierde la corrida).
- Fines de semana y festivos: una corrida de estados a las 09:00 y verificación 1 a 1 de todos los casos
  (CPNU ligera y, aparte, el portal en la cola `portal`) repartida en unas 20 horas.
- Todos los días, **confirmación continua** cada hora (reemplaza la recolección completa de cada hora):
  **revisión ligera de CPNU de TODOS los casos cada día** (decisión del dueño 2026-11-26: revisar cada
  2 días quedó descartado; ya no existe `CONFIRMACION_CADA_DIAS`), primero los revisados hace más tiempo,
  `casos/24` por hora (hábil), con tope de capacidad (descuenta el canal usado por los demás lotes y el
  atraso en cola) y aviso del déficit. El resumen diario informa el % de casos revisados en 24 h.
- **Revisión ligera (Plan 2c, Task 11).** Una sola petición a CPNU por radicado (`NumeroRadicacion`): si
  `fechaUltimaActuacion`, el conjunto de procesos (`idProceso`) y la marca de privado son los guardados,
  el caso queda revisado (revisión `sin_cambios`, `modo = ligera`) sin más peticiones. Si algo cambió
  (fecha nueva, proceso nuevo o quitado, privado), la reconciliación completa de siempre para ese
  radicado. `Detalle`, `Sujetos` y **todas** las actuaciones se refrescan una vez por semana por
  instancia (día = id módulo 7; `instancias.refresco_completo_at`), para ver autos registrados tarde con
  fecha vieja; si nunca se refrescó y tiene más de 8 días, o va atrasada, se refresca en la siguiente
  revisión y la confirmación la pone primero. Si la última actuación guardada es de los últimos 3 días,
  la ligera pide además las actuaciones nuevas (un segundo auto con la misma fecha). La prioritaria
  (siempre con actuaciones nuevas), la carga inicial y la recolección manual siguen completas.
- **Portal por radicado aparte de CPNU.** Los casos sin cobertura de estados (sin prefijo, sin formato,
  sin prefijo posible, sin despacho, estado fallido) van al portal en lotes de la cola `portal`, que no
  toman el canal de CPNU, en cada corrida; su CPNU va ligera en la cola `recoleccion` y **a lo sumo una
  vez al día por caso** (no si ya tuvo CPNU correcta hoy o en las últimas 20 h). La revisión ligera nunca consulta
  el portal de los casos cubiertos por estados.
- Un solo canal a CPNU (lock compartido entre colas); la prioritaria lo toma primero. **Ritmo
  adaptativo**: la pausa entre peticiones empieza en `CPNU_PAUSA_MS`, baja 10 % por cada
  `CPNU_RITMO_HORAS` sin 403/429 hasta `CPNU_PAUSA_MIN_MS` (1.500 ms) y sube de inmediato a
  `max(actual × 2, CPNU_PAUSA_MS)` ante un 403/429 (tope 20 s; más el enfriamiento); estado en la caché,
  común a todos los workers (el portal comparte igual su pausa fija). Un lote no empieza otro caso
  pasados 240 s (timeout 300 s). Capacidad estimada = `86400 × 0,9 / (pausa + latencia media)` casos por día.
  Detalle operativo: `docs/runbook.md` §8 y §8.3.

**Flujo de estados por juzgado (Plan 2c).** El directorio `despachos_portal` aprende de los títulos
de las publicaciones el prefijo con que el portal titula los estados de cada juzgado
(`<prefijo>_DD-MM-AAAA (n).pdf`). En cada corrida, por juzgado con casos seguidos y prefijo, se busca
la frase exacta entre comillas (día y 2 hábiles anteriores), se descarga el PDF de Justicia XXI y se
lee (`LectorEstadoJusticiaXxi`). Solo se guardan las filas de radicados seguidos (`estado_filas`:
fecha del estado, fecha del auto, anotación, instancia y asignación) y un `caso_publicacion` por caso;
cada caso que aparece va a la cola prioritaria (CPNU y portal). `ResolverFilaEstado` confirma la fila
contra CPNU (actuación del mismo día → vínculo `alta` y fijación `estado_pdf`); si CPNU no muestra el
proceso, asignación automática de confianza media cuando el radicado y el juzgado coinciden con una
sola instancia; si no, queda `por_revisar`. Los juzgados sin prefijo, sin formato, con prefijo vencido
o con falla, y los radicados sin despacho, se revisan por radicado. Cada corrida guarda sus conteos
(nunca radicados) y `/plataforma/recolector` los muestra junto con las colas, lo que queda por revisar,
la capacidad y el directorio.

**Por cada caso con al menos un seguimiento activo** (camino completo; en la revisión ligera solo el
paso 1 hasta la búsqueda, salvo cambio o refresco semanal):
1. CPNU `Consulta/NumeroRadicacion` (todas las páginas). Por cada proceso devuelto:
   - Si no existe la instancia (por `cpnu_id_proceso`), crearla y traer `Detalle` y `Sujetos`;
     emitir evento `instancia.nueva` (p. ej. "el caso ahora tiene actuaciones en la Corte").
   - Si `fechaUltimaActuacion` cambió o la última revisión completa tiene > 24 h: pedir
     `Actuaciones` **página por página hasta encontrar un `idRegActuacion` ya conocido**
     (la lista es descendente). Insertar todas las nuevas, nunca "solo la primera".
   - Refrescar `Sujetos` y `Detalle` una vez al día en el camino completo; en la revisión ligera,
     una vez por semana por instancia (con todas las actuaciones).
2. Portal: búsqueda por radicado recorriendo **todas** las páginas. Para cada resultado nuevo
   (`fileEntryId` no visto): abrir la vista, extraer el enlace al PDF (filtrando imágenes),
   clasificar `tipo`, extraer `numero_estado` y `fecha_fijacion` del nombre si es un estado,
   y asignar a la instancia cuyo despacho judicial coincide con el juzgado del extracto/nombre.
   Si no se puede determinar con certeza: `asignacion = por_revisar` (visible en el panel).
3. Calcular fechas de fijación (6.5) y pasar las novedades a `Novedades`.

**Cortesía con la Rama Judicial.** Máximo 3 solicitudes simultáneas por host, pausa
configurable entre lotes, reintento con espera exponencial en errores 5xx/timeouts, y
"cortacircuito": si una fuente falla N veces seguidas se pausa y se alerta al superadministrador
(equivalente al monitor de salud del sistema anterior). User‑Agent honesto de ProcesalIA
(decisión 2026-11-25; ver 4.1).

**Ejecución en hosting compartido.** El hosting ejecuta crons cada 5 min: un script corre
`schedule:run` cada minuto dentro de esos 5 min; el scheduler encola lotes pequeños en la cola
`database`, atendida por un worker por cola (`default`, `recoleccion`, `prioritaria`, `estados`, `portal`, `carga_inicial`) con
`flock -n` y `--max-time=290`. Locks (`withoutOverlapping`) evitan ejecuciones dobles.

**Carga estimada (Task 11).** Revisión ligera: ~1 solicitud a CPNU por radicado y día (más ~1/7 de
refrescos semanales de 3+ solicitudes y los casos con cambios). Con pausa de 1,5–5 s y ~1 s de
latencia caben unos 12.000–30.000 casos por día en el único canal; 7.000–10.000 casos activos caben.
Si se supera la capacidad del hosting, el módulo se mueve a un VPS sin tocar el resto.

### 6.5 Regla de fecha de fijación

Para cada actuación que no sea "Fijacion Estado", en este orden:
1. **CPNU:** si en la misma instancia existe una "Fijacion Estado" con la misma `fechaRegistro`,
   `fecha_fijacion = fechaInicial` de esa fijación → origen `cpnu_fijacion`.
2. **Portal:** si hay una publicación tipo `estado` de esa instancia que la incluya (subida en
   el mismo lote que la providencia y con fecha en el nombre) → origen `portal_estado`.
3. Si no: `fecha_fijacion = null`, origen `por_confirmar`. Nunca se usa la fecha de subida
   ni fechas encontradas en texto libre.

**Origen `estado_pdf` (Plan 2c), con precedencia sobre los anteriores.** Si la actuación tiene un
vínculo `alta` de origen `estado_fila` con una fila de un estado leído del PDF (`ResolverFilaEstado`:
misma fecha del auto que la `fechaActuacion` y, si hay varias ese día, la que la anotación nombra),
`fecha_fijacion` = fecha del estado al que pertenece la fila (`estado_filas.fecha_estado`), que es
cierta porque sale del encabezado del PDF. Con varias filas de fechas distintas, la más temprana
marcada `ambigua`. Ese vínculo confirmado no lo baja ni lo cambia el recálculo.

Las publicaciones tipo `providencia` heredan la `fecha_fijacion` del estado subido en el mismo
lote (misma instancia, misma `subida_at` exacta). Esta regla se basa en un solo caso real
verificado; **debe validarse con ≥ 20 radicados reales** del dueño antes de salir a producción
(tarea explícita del plan).

"Novedad del día D" = actuación o publicación con `fecha_fijacion = D`, más las que se vean por
primera vez el día D con `por_confirmar` (marcadas como tales).

**Vínculo PDF ↔ actuación** (tabla `actuacion_publicacion`: `actuacion_id`, `publicacion_id`,
`confianza` = `alta|por_revisar`). Candidatas: publicaciones tipo `providencia` de la misma
instancia cuya `fecha_fijacion` coincide con la de la actuación.
- Si en ese estado hay **una sola** actuación y **una sola** providencia → `alta`.
- Si hay varias, se intenta emparejar por palabras del nombre de la actuación en el título/extracto
  del PDF (p. ej. "AutoFijaFecha" ↔ "Auto Fija Fecha"); emparejamiento único → `alta`.
- En cualquier otro caso se vinculan **todas** las candidatas como `por_revisar`. Nunca se
  descarta un PDF ni se presenta un vínculo dudoso como seguro. La API expone la `confianza`.

**Paso 2 de la regla** usa la publicación tipo `estado` de la misma instancia con la misma
`subida_at` exacta (mismo lote) que la providencia vinculada.

**Notificación y día** *(decisión del asistente)*: una novedad se avisa **apenas se detecta**,
indicando su fecha de fijación ("se fija el 19‑may"), aunque se detecte la noche anterior; el
resumen del día D la vuelve a listar dentro del resumen (no como aviso nuevo). Si una novedad
avisada como `por_confirmar` obtiene luego su fecha real, se emite el evento webhook
`actuacion.actualizada` y **no** se reenvía correo, salvo que la fecha resultante sea distinta del
día en que se avisó; en ese caso se envía una sola corrección.

**Casos sin resultado en CPNU** (privados o aún no cargados) *(decisión del asistente)*: se siguen
solo por el portal, se marcan "solo portal" en el panel y la API, y se cobran igual (el servicio
de vigilancia se presta). Cada día se reintenta CPNU.

**Paso 2 se alcanza a través de los documentos de CPNU** *(Plan 2, tarea 5)*: el vinculador solo
propone vínculos para actuaciones que ya tienen fecha por el paso 1, así que una actuación sin
"Fijacion Estado" solo llega al paso 2 si su documento de CPNU corresponde a una providencia del
portal (mapa actuación → publicaciones que recibe la calculadora). Reglas de prudencia: si las
fijaciones candidatas dan fechas distintas, se toma la más temprana marcada `ambigua` y todos sus
vínculos quedan `por_revisar`; se descartan fijaciones anteriores a la `fechaActuacion` del auto;
una "Fijacion Estado" sin `fechaInicial` no se propaga; un lote con estados de fechas distintas no
da fecha (`por_confirmar`). Las fechas son días calendario de Bogotá.

### 6.6 Audiencias

Detección por patrones sobre `anotacion` (fechas en números y en letras, hora AM/PM). El resultado
se guarda como **detectada** y cada organización la **confirma o descarta** con un clic. Las
audiencias confirmadas aparecen en el panel, el correo y la API. Sin confirmación no se presentan
como hecho.

### 6.6.1 Lector de providencias por reglas (etapa 1, sin IA externa)

Decisión del dueño: leer los PDF desde la primera versión, **sin conexión y sin consumir tokens**.

- Por cada providencia nueva: descargar el PDF **en memoria**, extraer el texto (`pdftotext` del
  servidor si está disponible; si no, librería PHP de extracción de texto, a justificar al agregarla)
  y **descartar** el archivo. No se guarda el PDF ni el texto completo; solo lo extraído.
- Extractores por reglas, cada uno con pruebas sobre PDF reales anonimizados:
  tipo de providencia ("TIPO PROVIDENCIA: …", "AUTO …"), cédulas y NIT ("C.C. No.", "NIT"),
  partes del encabezado (demandante/demandado/causante), apoderados, curador, liquidador o
  conciliador designado, términos ("término de N días"), fecha y hora de audiencia (en números y
  en letras), y la página de donde sale cada dato.
- Todo lo extraído entra como **propuesta** en la bandeja de confirmación (la misma que se usará para
  identificación asistida); nada pasa a datos confirmados sin aprobación humana y registro de quién.
- Muestra revisada: 46 de 46 PDF del sistema anterior tienen capa de texto (ninguno escaneado). Un
  PDF sin texto se marca "requiere lectura manual".
- La extracción está detrás de una interfaz (`LectorProvidencias`) para conectar después un modelo
  abierto en servidor propio o la API de Claude sin cambiar el resto.

### 6.6.2 Importación de casos

Datos iniciales: el listado del dueño (206 filas, 4 chats). Cada chat se crea como **organización**
con el nombre del chat como nombre provisional (el dueño lo cambia después en el panel):
cuatro grupos de 98, 87, 13 y 8 filas (los nombres reales viven solo en el listado, fuera del repositorio).
El listado **no** se sube al repositorio; se carga por la función de importación del panel.

Reglas de importación (CSV/Excel), con informe de resultado por fila y sin bloquear todo el lote:
- Radicado válido = exactamente 23 dígitos. Otros formatos (p. ej. 21 dígitos, número penal SPOA)
  se rechazan con explicación y no se cobran.
- Repetidos dentro de la misma organización: se importan una vez y se informan.
- Probable error de copia (p. ej. sin el 0 inicial y coincide con otro radicado de la lista): se
  marca "revisar" y no se importa automáticamente.
- El juzgado escrito en el listado es solo referencia: el despacho real sale de CPNU (en la muestra,
  16 filas tenían un juzgado distinto al del código del radicado por reasignaciones).
- Radicados compartidos entre organizaciones (21 en la muestra) se consultan una sola vez.

### 6.7 Notificaciones

- **Correo:** resumen por usuario (sus casos asignados) en cada pasada con novedades, más un
  cierre diario a las 17:00–18:00. Configurable por organización: inmediato, resumen diario o ambos.
  Envío por SMTP del hosting a través de la capa de correo de Laravel, de modo que cambiar a un
  proveedor externo (Brevo, Amazon SES…) sea solo configuración. Los correos salen por la cola,
  con un tope por hora configurable para no exceder el límite del plan compartido. **Tarea del
  plan:** confirmar con Spaceship el límite real de envíos/hora y de procesos/CPU, y que el uso de
  cron cada minuto y consultas salientes está permitido. Si los límites no alcanzan, se propone
  al dueño un proveedor de correo pago antes de salir a producción.
- **Webhooks:** por organización, una o varias URL, eventos `actuacion.nueva`,
  `publicacion.nueva`, `instancia.nueva`, `audiencia.detectada`, `caso.actualizado`.
  Firmados con HMAC‑SHA256 (`X-ProcesalIA-Firma`), con `id` de evento idempotente;
  reintentos con espera exponencial hasta 24 h; bitácora de entregas visible al administrador.
- Deduplicación: un aviso por (organización, evento, entidad); nunca se repite.

### 6.8 API v1

- Base `/api/v1`, JSON, autenticación `Authorization: Bearer <token>` (Sanctum), habilidades
  `lectura`/`escritura`. Límite de tasa por token (p. ej. 60/min). Cada llamada suma a `uso_api`.
- Endpoints:
  - `GET /casos` (filtros `radicado`, `actualizado_desde`), `GET /casos/{radicado}` (con instancias y sujetos).
  - `POST /casos` (empezar a seguir un radicado), `DELETE /casos/{radicado}` (dejar de seguir).
  - `GET /actuaciones?radicado=&despacho=&fecha_fijacion_desde=&fecha_fijacion_hasta=&fecha_actuacion_desde=&fecha_actuacion_hasta=&actualizado_desde=`
    → **todas** las actuaciones que cumplan, paginadas; cada una con despacho emisor,
    fechas (actuación, registro, fijación + origen), número de estado si se conoce, términos,
    enlaces a PDF relacionados y `actualizado_at`.
  - `GET /publicaciones` (mismos filtros), `GET /audiencias` (confirmadas y detectadas, marcadas).
- Solo devuelve casos con seguimiento activo de la organización del token. Documentación
  OpenAPI publicada en `/api/docs`.

### 6.9 Cobro

**Unidad:** seguimiento activo (un caso = un radicado, con todas sus instancias).
**Prorrateo:** `días activos en el mes / días del mes` por seguimiento.

Tarifa (COP/mes; todos los valores configurables desde el panel de plataforma y por organización;
**decisión del dueño**, valores a verificar más adelante):

| Concepto | Valor |
|---|---|
| Precio por caso | $1.800 |
| Descuento por volumen: 101–500 casos | 10 % sobre **todos** los casos |
| Descuento por volumen: 501+ casos | 20 % sobre **todos** los casos |
| Mínimo mensual | $39.000 (panel, correo, webhooks, usuarios ilimitados) |
| API | +$150.000, incluye 50.000 consultas; $3.000 por 1.000 adicionales (a revisar) |
| Pago anual | descuento entre 10 % y 20 % (valor a definir; parámetro configurable) |

Reglas de cálculo:
- El descuento aplica a todos los casos del mes cuando se alcanza el umbral (decisión del dueño;
  se le advirtió que con 101 casos la factura queda por debajo de la de 100).
- El número de casos del mes = suma de días‑caso prorrateados; con ese número se elige el
  porcentaje de descuento *(decisión del asistente)*.
- Las consultas de API se cuentan **por organización** (suma de todas sus claves).
- Pago anual: el corte mensual se sigue generando como informe de consumo; los excedentes sobre lo
  prepagado se cobran aparte *(decisión del asistente)*.

El módulo `Cobro` genera un **corte mensual** por organización (detalle por caso y uso de API)
visible para Finanzas. Emisión DIAN y cobro en línea quedan fuera de etapa 1.

### 6.10 Datos personales (Ley 1581) y seguridad

- Cédulas/NIT cifradas en reposo (cast `encrypted` de Laravel) + índice ciego para búsqueda.
- Ninguna cédula entra sin confirmación humana; se registra quién y cuándo.
- Auditoría de accesos y cambios sobre datos personales; exporte y borrado por solicitud del titular.
- Términos y política de tratamiento aceptados por cada organización al registrarse.
- Contraseñas con hash por defecto de Laravel, 2FA opcional, sesiones seguras, CSRF, validación
  de toda entrada (radicado = exactamente 23 dígitos), consultas parametrizadas (Eloquent),
  tokens de API con hash, URLs de webhook validadas (solo `https`, sin IPs privadas).
- El "modo soporte" del superadministrador es temporal, explícito y queda auditado.

### 6.10.1 Retención: historial completo y eliminación de casos cerrados (dueño, 2026-11-25)

- Nunca se depura el historial de un caso activo: revisiones, actuaciones, publicaciones, documentos
  y novedades se conservan completos (un caso puede durar años y pasar meses sin actuaciones).
- Cuando un caso pasa a **cerrado**, se avisa al cliente (la organización) que será **eliminado
  automáticamente a los 90 días**, salvo que pida conservarlo. Pasados los 90 días sin esa
  solicitud, se elimina.
- Reglas definidas por el dueño (2026-11-25), a implementar en un plan propio:
  - **Cierre:** un caso pasa a cerrado cuando se registra una actuación de **sentencia**.
  - **Avisos:** al cerrarse se avisa al **abogado** asignado; recordatorio **cada 30 días**; a los
    **60 días** el aviso va al abogado **y** al administrador de la organización.
  - **Eliminación a los 90 días:** se borra el seguimiento de esa organización y, solo si ninguna
    otra organización sigue el caso, también sus datos públicos (actuaciones, publicaciones, etc.).
  - **Cobro:** el caso se cobra hasta que se **elimina**.
  - **Conservar:** si el cliente lo pide, el caso se conserva **1 año**.
  - **Archivar:** el abogado puede archivar un caso aunque esté abierto: deja de vigilarse y su
    información se guarda 1 año; el protocolo de eliminación empieza el día 275 (≈ mes 9) y se
    elimina el día 366.
  - **Últimos avisos:** un aviso diario los días **88, 89 y 90**; el **día 91** se elimina.
  - **Tres motivos de eliminación, todos con el mismo protocolo:** (1) por **solicitud del cliente**;
    (2) por **caso finalizado** (cerrado por sentencia); (3) por **caso archivado** (al cumplir su año).
  - **Texto de la advertencia:** en todos los casos se informa que la información seguirá en la
    herramienta y **se eliminará el día 90**; la eliminación real se ejecuta el **día 91** (un día de
    margen).
  - **Toda eliminación pasa por el protocolo de 90 días** (aviso inicial, recordatorio cada 30 días,
    a los 60 días también al administrador, avisos diarios los días 88-90, eliminación el día 91).
  - **Archivados y conservados (1 año):** la eliminación ocurre el **día 366**; por eso el protocolo
    de 90 días empieza **91 días antes** (día 275), de modo que su día 91 coincida con el 366.
  - **Contenido obligatorio de todo correo de eliminación:** el estado actual del caso
    (archivado, cerrado, conservado, etc.) y la **última actuación o estado** emitido por el
    juzgado (fecha, despacho y texto).
  - **Sentencia:** actuaciones cuyo texto contenga "Sentencia" o "Fallo" (incluye "Sentencia de
    primera instancia"); la lista exacta se ajusta con casos reales.

### 6.11 Despliegue

- Código en GitHub (`israel-duarte-carrasquilla/ProcesalIa`), rama por tarea, PR a `main`.
- La aplicación vive **fuera** de la carpeta pública; solo `public/` queda expuesta en la URL
  `procesalia.solutiontech.lat` (subdominio creado en Spaceship con "Agregar subdominio"). `.env` solo en el servidor.
- Despliegue: cPanel *Git Version Control* + `.cpanel.yml` (o script equivalente). Requiere
  Composer en el servidor o subir `vendor/` construido en CI; los assets se compilan en CI
  (GitHub Actions) para no depender de Node en el hosting.
- Crons: `schedule:run` cada minuto y `queue:work --stop-when-empty` cada minuto.
- Respaldos diarios de la base de datos (cPanel/JetBackup) y prueba de restauración documentada.
- Runbook: incluye la regla de **puerto saliente 448** y qué hacer si una fuente cambia de formato.

### 6.11.1 Gestión de usuarios y correo (Plan 1b, aprobado por el dueño 2026-11-25)

- **Correo:** SMTP de Spacemail (`mail.spacemail.com`, puerto 465, SSL) con el buzón
  `procesalia@solutiontech.lat` como remitente. La contraseña solo vive en el `.env` del servidor
  (la pone el dueño desde la Terminal). Comando `procesalia:probar-correo {email}` para verificar.
- **Invitaciones:** al crear un usuario se le envía un enlace para que **él mismo** defina su
  contraseña (vence en 7 días; se puede reenviar). Nadie elige contraseñas por otro.
- **Superadministrador:** en una organización existente puede agregar/invitar su primer
  administrador; puede invitar y desactivar usuarios de plataforma (`superadmin`, `finanzas_plataforma`).
- **Administrador de la organización:** lista los usuarios de su organización, invita (correo +
  nombre + rol de organización), cambia roles y desactiva/reactiva. No puede asignar roles de plataforma.
- **Desactivar, nunca borrar:** `users.desactivado_at`. Un usuario desactivado no puede iniciar
  sesión y sus sesiones abiertas se cierran en la siguiente petición. Se conservan su historial y su
  auditoría. Nadie puede desactivarse a sí mismo; no se puede desactivar al último administrador
  activo de una organización ni al último superadministrador activo.
- Todo cambio de usuario o rol se audita (`usuario.invitado`, `usuario.rol_cambiado`,
  `usuario.desactivado`, `usuario.reactivado`).

### 6.12 Etapa 2 (fuera de esta entrega, para que el diseño no la impida)

- **Identificación asistida:** propuestas de cédula/NIT para sujetos, con fuente citada
  (p. ej. "auto del 12‑nov, pág. 2"); un humano aprueba/corrige/rechaza; solo lo aprobado se
  guarda (tabla de propuestas separada de los datos confirmados).
- WhatsApp Business API oficial como canal adicional de `Notificaciones`.
- Factura electrónica DIAN vía proveedor y pagos en línea (p. ej. Wompi).
- **Lector IA de providencias** (mejora opcional sobre el lector por reglas de 6.6.1):
  - Por cada providencia nueva, el PDF se descarga **en memoria**, se envía a la API de Claude
    (acepta PDF directamente, incluidos escaneados) y se **descarta**; nunca se guarda el archivo.
  - Claude devuelve datos estructurados según un esquema fijo: tipo de providencia, partes con
    cédula/NIT si aparecen, apoderados, liquidador/conciliador, términos (inicio/fin), fecha y hora
    de audiencia, decisión en una frase, y la **página** de donde sale cada dato.
  - Todo lo extraído entra como **propuesta** pendiente de confirmación humana (misma bandeja que
    la identificación asistida); nada pasa a los datos confirmados sin aprobación.
  - No requiere base vectorial: cada providencia cabe completa en una sola consulta. Una función
    futura de "pregúntale al caso" puede enviar las providencias del caso completas (contexto de
    1M de tokens) sin infraestructura RAG adicional.
  - Modelo: Claude Opus 5.5 (US$4 / US$20 por millón de tokens de entrada / salida). Estimado a
    validar: ~US$0,05–0,10 por providencia de 5 páginas; con la API de lotes (asíncrona, 50 %
    menos) ~US$0,03–0,05. Se cobra al cliente como adicional y se mide por organización.
  - Ley 1581: enviar documentos a un proveedor en EE. UU. es transferencia internacional; debe
    constar en la política de tratamiento aceptada por cada organización, y cada organización
    debe poder activar o desactivar el lector.
- Texto completo de providencias (hoy solo el extracto del portal).

## 7. Pruebas

- **Lógica pura con pruebas unitarias** (dado/cuando/entonces): `Fijacion`, `Calendario`
  (festivos), `Cobro` (prorrateo, escalones, mínimo), normalización de radicados y nombres,
  clasificación de publicaciones, detección de audiencias, asignación PDF→instancia.
- **Fuentes con fixtures**: respuestas reales de CPNU y HTML del portal guardadas como archivos
  (anonimizando nombres de personas) para probar el parseo sin red.
- **Aislamiento entre organizaciones**: pruebas que intentan leer datos de otra organización por
  web y por API y deben fallar.
- **Casos de regresión del sistema anterior**: dos autos el mismo día → ambos se guardan; estado
  subido el día anterior → no aparece como novedad del día de subida; radicado con dos instancias
  → dos instancias separadas.
- Cada prueba se valida rompiendo el código a propósito y viendo que falla.

## 8. Decisiones tomadas por el dueño

- Multi‑organización con varios usuarios y niveles de acceso; roles de la sección 6.2,
  incluidos Analista de datos y Finanzas.
- Cada abogado ve solo los casos asignados.
- Avisos en etapa 1: correo + panel web + webhook. WhatsApp después.
- No almacenar PDF, solo enlaces.
- Cédula/NIT: la aporta cada organización al registrar sus clientes; la identificación asistida
  con confirmación humana es un proceso aparte (etapa 2).
- Modelo **caso + instancias**; identidad de instancia = radicado + despacho; se cobra **por caso**;
  cada respuesta identifica el despacho que la emite.
- Laravel (PHP) + MySQL en el hosting actual de Spaceship (Opción A).
- Precio único por caso con descuento por volumen sobre todos los casos (6.9).
- Lector de providencias por reglas desde la etapa 1, sin IA externa (6.6.1).
- Cada chat del sistema anterior = una organización (6.6.2).
- Alta de organizaciones por registro con aprobación manual o por creación del superadministrador.
- Subdominio `procesalia.solutiontech.lat`.
- Nombre: ProcesalIA. Código en GitHub; aplicación en Spaceship.

## 9. Decisiones propuestas por el asistente (revisar)

- Datos judiciales compartidos entre organizaciones; datos privados aislados.
- Regla de fecha de fijación de 6.5 (pendiente de validar con más casos).
- Horario del recolector de 6.4 (cada hora 07–18 + pasada nocturna); reemplazado por el del Plan 2c (6.4).
- Audiencias detectadas con confirmación por organización.
- Roles sin dependencias externas (policies de Laravel); Sanctum para la API.
- Etapa 1 incluye importación de casos desde Excel/CSV.

## 10. Lo que queda al constructor

- Estructura interna de carpetas de Laravel siguiendo los módulos de 6.1.
- Diseño visual del panel (Blade + Tailwind vía starter oficial de Laravel).
- Patrones exactos de detección de audiencias y de clasificación de publicaciones.
- Tamaños de lote, pausas y umbrales del cortacircuito.

## 11. Preguntas abiertas

Ninguna que bloquee la etapa 1.

### Decisión P2 (dueño): terminaciones del radicado

Radicados con los mismos 21 primeros dígitos y distinta terminación (p. ej. `050013103001202400001`
+ `00`, `03`) son **un solo caso** y se cobran una vez. Pero cada terminación se vigila por separado
(CPNU y portal se consultan con los 23 dígitos completos), es una o varias **instancias**, y sus
actuaciones nunca se fusionan:
- Dos terminaciones activas con respuestas el mismo día → todas se guardan (identidad por
  `idRegActuacion` / `fileEntryId`, nunca por radicado) y cada una indica radicado completo,
  despacho emisor, fecha de fijación y número de estado.
- El correo agrupa por caso y lista cada instancia y cada actuación por separado.
- API y webhooks: un evento por actuación, con `radicado` completo y `caso` (base) para que el
  cliente agrupe o no.
- Un PDF del portal se asigna a la terminación cuyo radicado aparece en su título/texto
  (incluye forma corta "2024-00001-03"); si es ambiguo, `por_revisar`.
- Importación: filas de la misma organización con la misma base se unen en un solo caso con
  varias instancias.
