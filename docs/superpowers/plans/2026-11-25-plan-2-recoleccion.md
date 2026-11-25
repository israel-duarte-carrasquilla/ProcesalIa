# ProcesalIA — Plan 2: Recolección (CPNU + Publicaciones Procesales)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Consultar automáticamente CPNU y el portal de Publicaciones Procesales para cada caso seguido, guardar **todas** las actuaciones y publicaciones con su despacho emisor y una fecha de fijación confiable, y dejarlo visible en la ficha del caso. Sin avisos todavía (Plan 4 los consume).

**Architecture:** `app/Fuentes/{Cpnu,Portal}` = solo I/O y traducción a objetos simples (probadas con respuestas grabadas). `app/Dominio/{Calendario,Fijacion}` = reglas puras. `app/Recoleccion` = reconciliación con la base (sin HTTP dentro) y orquestación (scheduler → jobs por lotes en cola `database`). Eventos de dominio (`InstanciaNueva`, `ActuacionNueva`, `PublicacionNueva`, `ActuacionActualizada`) que por ahora nadie escucha.

**Tech Stack:** Laravel 12 (cliente HTTP, scheduler, colas `database`, eventos), PHP 8.2, `DOMDocument`/`DOMXPath` nativos para el HTML del portal. Sin dependencias nuevas.

**Spec:** `docs/superpowers/specs/2026-11-24-procesalia-design.md` (secciones 4, 6.3, 6.4, 6.5)

## Global Constraints

- PHP 8.2.36; producción MariaDB; sin dependencias nuevas.
- Identidad de instancia = **radicado completo (23) + `cod_despacho`**; nunca se crea una instancia sin `cod_despacho` (lo da CPNU `Detalle.codDespachoCompleto`).
- Identidad de actuación = `cpnu_id_reg_actuacion`; de publicación = `portal_file_entry_id`. **Nunca** se deduplica por radicado ni por fecha.
- Nunca se guarda el PDF ni su texto completo; solo enlaces y extracto del portal.
- La fecha de fijación **nunca** sale de la fecha de subida ni de texto libre (spec 6.5).
- Cortesía: máx. 3 solicitudes simultáneas por host, pausa configurable entre solicitudes, reintentos con espera exponencial ante 5xx/timeouts, User-Agent de navegador, cortacircuito por fuente.
- Fixtures de pruebas: respuestas con la **forma** real (spec §4) pero **datos inventados** (radicados `05001...`, nombres ficticios). Nunca datos reales en el repo.
- Fechas en UTC; `fecha_*` de CPNU son fechas sin hora (se guardan como `date`).
- Commits pequeños con prefijo y las dos líneas de atribución.

## Review Focus

1. **Dos autos del mismo radicado el mismo día** (y dos "Fijacion Estado" el mismo día) → ambos se guardan con su fecha de fijación. Prueba en Task 5 y Task 6.
2. **Estado subido la tarde anterior** (subida 18‑may, fijación 19‑may) → `fecha_fijacion` = 19‑may; nunca 18‑may. Prueba en Task 5.
3. **Un radicado con varios procesos en CPNU** (juzgado + tribunal) y **PDF del portal de otro despacho** → instancias separadas; el PDF se asigna a la terminación/despacho correcto o queda `por_revisar`. Pruebas en Task 6.
4. **CPNU caído, timeout, HTML del portal cambió o JSON inesperado** → la revisión queda registrada como error, no se borra ni corrompe nada; tras 5 minutos de fallos se abre un incidente y se avisa a todos los usuarios activos (en horario hábil). Pruebas en Tasks 2, 3 y 7.
5. **Dos ejecuciones simultáneas del recolector** (cron + manual) → no duplican filas (únicos en BD + `withoutOverlapping`). Prueba en Task 7.

---

### Task 1: Calendario de días hábiles de Colombia

**Files:** Create `app/Dominio/Calendario/Festivos.php`, `app/Dominio/Calendario/CalendarioHabil.php`; Test `tests/Unit/Dominio/CalendarioTest.php`

**Interfaces — Produces:**
- `Festivos::delAnio(int $anio): array<string>` (fechas `Y-m-d`): fijos (1‑ene, 1‑may, 20‑jul, 7‑ago, 8‑dic, 25‑dic), trasladables al lunes por Ley 51 de 1983 (6‑ene, 19‑mar, 29‑jun, 15‑ago, 12‑oct, 1‑nov, 11‑nov) y los de Pascua (Jueves y Viernes Santo; Ascensión +43, Corpus +64, Sagrado Corazón +71 días desde Pascua, trasladados a lunes según la ley). Pascua por algoritmo (no tabla).
- `CalendarioHabil::esHabil(\DateTimeInterface $fecha): bool` (lunes–viernes y no festivo); `siguienteHabil(...)`.
- [ ] Tests con los festivos publicados de 2026 y 2027 (lista completa por año), fines de semana y un caso de 6‑ene en domingo → lunes 7‑ene.
- [ ] Implementar; romper el traslado a lunes y ver fallar; commit `feat: calendario de días hábiles de Colombia`.

### Task 2: Cliente CPNU

**Files:** Create `app/Fuentes/Cpnu/{ClienteCpnu,ProcesoCpnu,DetalleCpnu,SujetoCpnu,ActuacionCpnu,ErrorFuente}.php`, `config/fuentes.php`; Test `tests/Unit/Fuentes/ClienteCpnuTest.php`, fixtures `tests/Fixtures/cpnu/*.json` (sintéticos)

**Interfaces — Produces:**
- `config('fuentes.cpnu.base')` = `https://consultaprocesos.ramajudicial.gov.co:448/api/v2`, timeouts (conexión 10 s, total 25 s), `pausa_ms` 300, `user_agent`.
- `ClienteCpnu::buscarPorRadicado(string $radicado23): array<ProcesoCpnu>` (todas las páginas de `Procesos/Consulta/NumeroRadicacion?numero=&SoloActivos=false&pagina=N`).
- `detalle(int $idProceso): DetalleCpnu` (incluye `codDespachoCompleto`, `despacho`, `ponente`, `tipoProceso`, `claseProceso`, `subclaseProceso`, `ultimaActualizacion`).
- `sujetos(int $idProceso): array<SujetoCpnu>` (todas las páginas; `nombreRazonSocial` con saltos de línea/tabs colapsados).
- `actuacionesHasta(int $idProceso, ?int $ultimoIdConocido): array<ActuacionCpnu>` — pide páginas (40 por página, orden descendente) **hasta encontrar `$ultimoIdConocido`** o agotar páginas; devuelve solo las nuevas, en orden cronológico ascendente.
- Errores de red/5xx/JSON inválido → `ErrorFuente` (con tipo `red|http|formato`); reintento 2 veces con espera exponencial (sin reintento en 4xx). 404 de búsqueda vacía = lista vacía.
- [ ] Tests con `Http::fake`: varias páginas de actuaciones y corte al encontrar el id conocido; dos procesos para un radicado; nombres con `\r\n\t`; 500 dos veces y luego 200; JSON roto → `ErrorFuente(formato)`; timeout.
- [ ] Implementar; commit `feat: cliente de Consulta de Procesos (CPNU)`.

### Task 2b: Documentos de actuaciones en CPNU (verificado 2026-11-25 desde el hosting)

**Files:** Modify `app/Fuentes/Cpnu/ClienteCpnu.php`; Create `app/Fuentes/Cpnu/DocumentoCpnu.php`; Test `tests/Unit/Fuentes/ClienteCpnuTest.php` (+ fixture sintético)

**Interfaces — Produces:**
- `ClienteCpnu::documentosActuacion(int $idRegActuacion): array<DocumentoCpnu>` — `GET /Proceso/DocumentosActuacion/{idRegActuacion}` devuelve una **lista** de objetos con `idRegDocumento, idConexion, consActuacion, guidDocumento_SXXIW, nombre, descripcion, tipo, fechaCarga`. 404 o lista vacía → `[]`.
- `ClienteCpnu::urlDescarga(int $idRegDocumento): string` = `{base}/Descarga/Documento/{idRegDocumento}` (responde `application/pdf`). **No se descarga el PDF** en la recolección; solo se guarda el enlace.
- Procesos privados: si `sujetosProcesales` o `despacho` contienen `PROCESO PRIVADO`, `ProcesoCpnu::esPrivado` = true (además del campo `esPrivado`).
- [ ] Tests con `Http::fake` (lista con 2 documentos, lista vacía, 404, formato inválido); commit `feat: documentos de actuaciones en CPNU`.

### Task 3: Cliente del portal de Publicaciones Procesales

**Files:** Create `app/Fuentes/Portal/{ClientePortal,ResultadoPortal,ParserPortal}.php`; Test `tests/Unit/Fuentes/{ParserPortalTest,ClientePortalTest}.php`, fixtures `tests/Fixtures/portal/{busqueda_p1.html,busqueda_p2.html,vista.html,vista_solo_imagenes.html}` (estructura real, datos inventados)

**Interfaces — Produces:**
- `ClientePortal::buscar(string $radicado23): array<ResultadoPortal>` — recorre **todas** las páginas (`delta=20`, paginación del portal) hasta no haber más resultados.
- `ResultadoPortal`: `fileEntryId` (de la URL de vista), `titulo`, `subidaAt` (de "el día dd-mmm-yyyy H:MM", meses en español, zona America/Bogota → UTC), `subidaPor`, `extracto`, `urlVista`.
- `ClientePortal::urlPdf(ResultadoPortal $r): ?string` — abre la vista y devuelve el primer enlace `/documents/...` que no sea imagen (`png|jpe?g|gif|svg|ico|webp|/image/`), con `\x3d`/`\x26` decodificados y sin `previewFileIndex`; `null` si no hay.
- `ParserPortal::clasificar(string $titulo): string` (`estado` si el título empieza por "ESTADO"/"Estado No."; `providencia` si contiene el radicado o palabras de providencia; si no `otro`), `numeroEstado(string $titulo): ?string`, `fechaFijacionDeEstado(string $titulo): ?string` (formatos vistos: `_19-05-2026`, `DEL 04 DE NOVIEMBRE DE 2026`, `Martes, 16 De Junio De 2026`, `Viernes 31-Julio-2026`).
- HTML sin la estructura esperada (cero `li.list-group-item` pero página con "resultados") → `ErrorFuente(formato)` (no lista vacía silenciosa).
- [ ] Tests del parser con cada formato de título; búsqueda paginada; vista con imágenes y PDF; vista solo imágenes → null; HTML cambiado → error.
- [ ] Implementar; commit `feat: cliente del portal de Publicaciones Procesales`.

### Task 4: Tablas y modelos de datos públicos

**Files:** Create migraciones `create_sujetos_table`, `create_actuaciones_table`, `create_publicaciones_table`, `create_actuacion_publicacion_table`, `create_revisiones_table`, `create_documentos_table`, `create_incidentes_fuente_table`, `create_estado_fuentes_table`; modelos `Sujeto`, `Actuacion`, `Publicacion`, `Revision`, `EstadoFuente`; Modify `Instancia` (relaciones; guarda que impida guardar sin `cod_despacho`), `Caso` (relaciones); Test `tests/Feature/Recoleccion/ModelosTest.php`

**Interfaces — Produces:** columnas exactas del spec §6.3 para `sujetos`, `actuaciones`, `publicaciones`, `actuacion_publicacion` (`confianza` `alta|por_revisar`), `revisiones` (`fuente`, `caso_id`, `inicio`, `duracion_ms`, `resultado` `ok|error|sin_cambios`, `error_tipo`, `error_mensaje` truncado a 500); `estado_fuentes` (`fuente` única, `fallos_consecutivos`, `abierto_hasta`, `ultimo_error`, `alerta_enviada_at`). Además `instancias.solo_portal` (bool). `documentos`: `actuacion_id`, `cpnu_id_reg_documento` (único), `nombre`, `descripcion`, `tipo`, `fecha_carga`, `url_descarga`. `incidentes_fuente`: `fuente`, `inicio_at`, `fin_at` (null mientras dure), `duracion_segundos`, `ultimo_error`, `aviso_caida_enviado_at`, `aviso_restablecimiento_enviado_at`, `usuarios_avisados`. Índices únicos en `cpnu_id_reg_actuacion`, `portal_file_entry_id`, `cpnu_id_reg_sujeto`.
- [ ] Tests: únicos impiden duplicados; `Instancia` sin `cod_despacho` → excepción; relaciones.
- [ ] Commit `feat: tablas de sujetos, actuaciones, publicaciones y revisiones`.

### Task 5: Reglas de fecha de fijación y vínculo PDF↔actuación (puras)

**Files:** Create `app/Dominio/Fijacion/{ReglaFijacion,VinculadorPublicaciones,ActuacionDatos,PublicacionDatos,ResultadoFijacion}.php`; Test `tests/Unit/Dominio/FijacionTest.php`

**Interfaces — Produces:**
- `ReglaFijacion::calcular(array<ActuacionDatos> $actuacionesInstancia, array<PublicacionDatos> $publicacionesInstancia): array<int, ResultadoFijacion>` (por id de actuación: `fecha`, `origen` `cpnu_fijacion|portal_estado|por_confirmar`) — exactamente los 3 pasos del spec 6.5; "Fijacion Estado" quedan con su propia `fechaInicial`.
- Publicaciones `providencia` heredan la fecha del `estado` del mismo lote (misma instancia y misma `subida_at` exacta).
- `VinculadorPublicaciones::vincular(...)`: reglas de `alta`/`por_revisar` del spec 6.5 (una y una → alta; varias → emparejar por palabras normalizadas del nombre de la actuación en título/extracto, único → alta; resto → todas `por_revisar`).
- [ ] Tests con los casos del spec: dos "Auto Ordena" con `fechaRegistro` 16‑may + dos "Fijacion Estado" 19‑may → ambos 19‑may `cpnu_fijacion`; estado subido 18‑may 9:17 con `_19-05-2026` y providencia del mismo lote → 19‑may `portal_estado`; actuación sin fijación ni estado → `por_confirmar`; "Auto Fija Fecha" con `fechaInicial`=fijación no se confunde con término; emparejamiento "AutoFijaFecha" ↔ "Auto Fija Fecha".
- [ ] Commit `feat: regla de fecha de fijación y vínculo de documentos`.

### Task 6: Reconciliación de un caso

**Files:** Create `app/Recoleccion/{ReconciliadorCaso,ResultadoRecoleccion}.php`, `app/Events/{InstanciaNueva,ActuacionNueva,PublicacionNueva,ActuacionActualizada}.php`; Test `tests/Feature/Recoleccion/ReconciliadorCasoTest.php`

**Interfaces — Consumes:** Tasks 2–5. **Produces:** `ReconciliadorCaso::recolectar(Caso $caso, ClienteCpnu $cpnu, ClientePortal $portal): ResultadoRecoleccion` — para cada radicado completo seguido del caso: CPNU (crear instancias nuevas con Detalle+Sujetos; actuaciones nuevas hasta la última conocida si cambió `fechaUltimaActuacion` o pasaron >24 h; sujetos/detalle 1 vez al día); portal (publicaciones nuevas, `urlPdf`, clasificación, asignación a instancia por radicado completo en título/extracto o forma corta `2024-00001-03` + despacho; si ambiguo `por_revisar`); para cada actuación nueva con `conDocumentos=true` pide `documentosActuacion` y guarda sus enlaces (vínculo **seguro**, origen CPNU); recalcula fijación y vínculos portal↔actuación de las instancias tocadas (el vínculo por portal solo se usa cuando la actuación no tiene documento en CPNU); marca `solo_portal` si CPNU no devuelve procesos; emite eventos solo por filas **nuevas** (y `ActuacionActualizada` si una `por_confirmar` obtiene fecha). Todo idempotente: correr dos veces seguidas no crea ni emite nada nuevo.
- [ ] Tests con clientes falsos (dobles de prueba): radicado con 2 procesos → 2 instancias; dos autos mismo día → 2 actuaciones + 2 eventos; segunda corrida → 0 eventos; PDF con forma corta de otra terminación → asignado a esa instancia; PDF sin radicado identificable → `por_revisar`; CPNU vacío → `solo_portal`; error de CPNU → se guarda lo del portal y se reporta el error.
- [ ] Commit `feat: reconciliación de un caso con CPNU y el portal`.

### Task 7: Orquestación, monitor de disponibilidad y avisos de caída

**Files:** Create `app/Recoleccion/{PlanificadorRecoleccion,MonitorDisponibilidad,HorarioComunicaciones}.php`, `app/Jobs/RecolectarLote.php`, `app/Console/Commands/{Recolectar,VerificarFuentes}.php`, `app/Notifications/{FuenteCaida,FuenteRestablecida}.php`, `app/Models/IncidenteFuente.php`; Modify `routes/console.php`, `config/fuentes.php`, layout de la app (franja de aviso); Test `tests/Feature/Recoleccion/{OrquestacionTest,MonitorDisponibilidadTest}.php`

**Decisiones del dueño (2026-11-25):** las **revisiones corren siempre** (todos los días, todas las horas); la caída se **confirma tras 5 minutos** de fallos (5 verificaciones fallidas seguidas, una por minuto); el restablecimiento se confirma con 2 verificaciones exitosas seguidas; **correos y comunicaciones solo en días hábiles de 07:00 a 19:00 (Bogotá)**; los avisos van a **todos los usuarios activos** (todas las organizaciones y la plataforma); se guarda cada caída con su duración. Tráfico normal alto de la Rama: 08:00, 14:00 y 16:00 (los juzgados publican de 08:00 a 16:00).

**Interfaces — Produces:**
- `procesalia:verificar-fuentes` cada minuto (schedule, sin `withoutOverlapping` largo; timeout 20 s por fuente): consulta liviana a CPNU (búsqueda de un radicado de control configurable) y al portal (búsqueda de un radicado de control). `MonitorDisponibilidad` lleva `fallos_consecutivos`/`exitos_consecutivos` en `estado_fuentes`; al 5.º fallo abre `IncidenteFuente` (inicio = primer fallo); con 2 éxitos lo cierra (fin, duración).
- Avisos: al abrir y al cerrar un incidente se encolan `FuenteCaida` / `FuenteRestablecida` para todos los usuarios activos, **solo si `HorarioComunicaciones::permitido(ahora)`** (día hábil de Task 1 y 07:00–19:00). Si un incidente abre fuera de horario y sigue abierto al iniciar el horario, el aviso de caída sale a las 07:00 del siguiente día hábil; si abrió y cerró fuera de horario, no se envían correos (solo queda en el historial). El restablecimiento solo se avisa si se avisó la caída. Envío por la cola en tandas (configurable, p. ej. 50 por minuto) para no superar el límite del SMTP.
- Mientras una fuente tenga incidente abierto: el recolector la salta y todos los usuarios ven una franja en el panel ("Consulta de Procesos no responde desde las 10:42"). Al cerrarse, se encola una **recolección completa inmediata** de esa fuente.
- Recolección: cada hora (configurable) **todos los días**, lotes de 25 casos con seguimiento activo, `withoutOverlapping`; cada caso registra `revisiones` por fuente.
- Comando `procesalia:recolectar {radicado?} {--fuente=cpnu|portal|ambas}`.
- Superadministrador: historial de incidentes (fuente, inicio, fin, duración, usuarios avisados) en `/plataforma/recolector` (Task 8).
- [ ] Tests: 4 fallos no abren incidente, el 5.º sí (inicio = primer fallo); 2 éxitos cierran con duración correcta; caída en día hábil 10:00 → aviso inmediato a todos los usuarios activos (no a desactivados); caída sábado → sin correo; caída a las 05:00 que sigue a las 07:00 de un día hábil → aviso a las 07:00; caída 20:00–23:00 → sin correos, incidente guardado; restablecimiento sin aviso de caída previo → sin correo; mientras hay incidente, el lote salta esa fuente; al cerrar se encola recolección completa; recolección corre en fin de semana; dos ejecuciones simultáneas no duplican.
- [ ] Commit `feat: monitor de disponibilidad de la Rama Judicial y orquestación`.

### Task 8: Ficha del caso y estado del recolector

**Files:** Modify `CasosController@show`, `resources/views/casos/show.blade.php`; Create `app/Http/Controllers/Plataforma/RecolectorController.php`, vista `plataforma/recolector.blade.php`; Test `tests/Feature/Recoleccion/FichaCasoTest.php`

**Interfaces — Produces:** ficha del caso (solo con `Seguimiento::instancias()` — nunca instancias de terminaciones que la org no sigue): por instancia, despacho y ponente, partes (rol + nombre), línea de tiempo de actuaciones (fecha actuación, **fecha de fijación + origen** con etiqueta "por confirmar" visible, número de estado, término inicio/fin, documentos vinculados con su confianza), publicaciones `por_revisar`. Superadmin: `/plataforma/recolector` con estado de fuentes, últimas revisiones agregadas (conteos, errores), **sin** datos de casos.
- [ ] Tests: la ficha no muestra instancias de terminaciones no seguidas; "por confirmar" visible; superadmin ve estado sin radicados.
- [ ] Commit `feat: ficha del caso con actuaciones y estado del recolector`.

### Task 9: Validación con casos reales (con el dueño) y activación

- [ ] Desplegar; correr `procesalia:recolectar` sobre **20 radicados reales** elegidos con el dueño (incluir: dos autos el mismo día, segunda instancia/tribunal, juzgado distinto al del código del radicado, y uno sin resultados en CPNU).
- [ ] Para cada uno, comparar en la ficha: actuaciones vs CPNU web, fecha de fijación vs el estado publicado, PDFs y su asignación. Registrar resultados en `docs/validacion-plan-2.md` (sin datos personales: solo radicado enmascarado `…NNNNN` y conclusiones).
- [ ] Si la regla 6.5 falla en algún caso: detener, ajustar con prueba de regresión y repetir.
- [ ] Activar el schedule en producción (los crons ya existen) y vigilar 2 días hábiles el estado del recolector.
