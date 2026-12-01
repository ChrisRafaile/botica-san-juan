# Informe Final · Sección V: Operación del Sistema (S18)

**Proyecto:** Botica San Juan · Sistema Web de Gestión Farmacéutica, POS Offline y Portal Cliente  
**Estado del proyecto:** Finalizado en **v0.9.0**  
**Alcance de este documento:** Puntos **28 al 34** del Informe Final (Sección V · Operación del Sistema). El entregable previo **APF3** (`docs/INFORME-APF3.md` y su `.docx`) permanece intacto como registro histórico.

---

## 28. Correcciones al APF3

La **Tabla 64** de `docs/INFORME-APF3.md` dejó cuatro observaciones de contenido (`O-B1` a `O-B4`), a las que se sumaron tres observaciones de forma y coherencia del documento heredado (`O-F1` a `O-F3`). Todas quedaron resueltas al cierre en **v0.9.0**:

| N.º | Observación | Corrección aplicada | Evidencia / Apartado |
|---|---|---|---|
| **O-B1** | Figuras 43 y C.3 mostraban ejecuciones previas (98/246 y 139/421). | Se re-ejecutaron las suites completas sobre PostgreSQL 16 y Vitest hasta el corte **v0.9.0** (**526** backend / **1 764** aserciones, **217** frontend, **743** total). | Figuras 23 y 43; apartado **33.1** |
| **O-B2** | La Figura 11 rotulaba «26 migraciones» dentro del PNG (en APF3 eran 46/49). | Se creó `docs/scripts/generar-figura11.py` para contar dinámicamente las migraciones y regenerar el diagrama sin cifras fijas (**62** al cierre). | `docs/evidencias/figura11/LEEME.md`; Figura 11 |
| **O-B3** | Cifras del portal público desalineadas entre Inicio, Sobre Nosotros y pie. | Texto homologado en `Hero.vue`, `Stats.vue`, `AboutContent.vue` y `Footer.vue` («+800 productos farmacéuticos», «Más de 8 años de servicio»). | Portal público en producción |
| **O-B4** | 884 productos apuntaban a `images/default_image.png` con respuesta `404`. | Respaldo verificado con `200` (`image/png`, 512×512) y extracción/emparejamiento de fotografías reales (**194** productos con foto en producción). | `docs/evidencias/produccion/INFORME-QA-PROD.md` |
| **O-F1** | Extensión excesiva del informe acumulado (111 páginas) por capturas y tablas repetidas. | Síntesis estructural de capítulos I–XXV, XXVI y anexos manteniendo los 34 puntos de la guía dentro del tope máximo de 96 páginas (91 páginas al cierre). | Documento final S18 |
| **O-F2** | Temas adelantados de semanas posteriores presentados antes de tiempo. | Reordenamiento por etapa (APF1, APF2, APF3, S18) delimitando el cierre operativo en el capítulo XXVI. | Estructura I–XXVIII |
| **O-F3** | Inconsistencias de estado entre Sprints (tiempos futuros y conteos de pruebas desactualizados). | Unificación temporal al estado final cerrado: Sprints 1–6 completados, versión **v0.9.0** en producción y brechas declaradas como trabajo futuro. | Capítulos I–XXVI |

Con las correcciones cerradas y el sistema desplegado con monitoreo externo, bitácora persistente de eventos, gestión formal de incidentes, política de respaldos y simulacro de restauración verificado, **el sistema se opera y gobierna como un servicio de TI**.

El tablero del proyecto en vista de lista confirma el cierre íntegro de los Sprints 1 al 6 de desarrollo, con las doce historias de usuario (`HU01` a `HU12`) en estado Hecho sobre la versión final `v0.9.0`. Asimismo, las actividades operativas de la Semana 18 (`#73` a `#77`) figuran completadas y cerradas con su evidencia documental, mientras que los cuatro ítems remanentes (`#78` a `#81`) quedaron registrados como cerrados sin planificar (`not_planned`) y trasladados a trabajo futuro (aunque el respaldo diario automático se implementó posteriormente mediante el workflow `backup-diario.yml`).

@@FIGURA:S18-06-sprint-board-lista.png,S18-01-scrum-board.png|Vista en lista del tablero Scrum al cierre de la Semana 18: historias HU01 a HU12 y tareas operativas #73 a #77 completadas, con los ítems #78 a #81 trasladados a trabajo futuro.@@

---

## 29. Monitoreo del sistema: indicadores, umbrales y mecanismos

Siguiendo `docs/MONITOREO-Y-UMBRALES.md`, los compromisos de las **Tablas 33 y 34 del APF1** se convirtieron en reglas ejecutables de seis elementos (`canal`, `agregación`, `métrica`, `comparador`, `valor`, `ventana`) con doble umbral (**preventivo** y **crítico**).

### 29.1. Enfoque de monitoreo aplicado

| Dimensión | Qué significa | Qué hace Botica San Juan |
|---|---|---|
| **Activo** | Sondeo periódico hacia el servicio para comprobar respuesta. | `GET /api/salud` (PDO a PostgreSQL, `200 ok:true` o `503`), `GET /api/health/db`, `healthcheck_monitor.ps1` y monitor externo Better Stack cada 3 min. |
| **Pasivo** | Registro de eventos y trazas generados por el tráfico real. | Tabla `eventos_operacion` (`/admin/eventos`), middleware `AuditCriticalChanges` (canal `audit`), y Sentry/PostHog en producción desde el 24-11-2026. |
| **Reactivo** | Respuesta tras detectar una falla o interrupción. | Alerta de Better Stack por caída de `/api/salud` o de Sentry por excepción 5xx, activando el flujo de incidentes (punto 31). |
| **Proactivo** | Detección de señales de riesgo antes de la caída. | Umbrales preventivos (p95, tasa de error, conteo en bitácora M12) y segmentación por criticidad (mostrador a la mitad del umbral base). |

### 29.2. Estrategias de monitoreo aplicadas

- **Disponibilidad:** Sondeo externo de `GET /api/salud` en Better Stack y página pública `https://botica-san-juan.betteruptime.com`.
- **Rendimiento:** Trazas `p95` de rutas de lectura en Sentry Performance (instrumentado, sin regla de alerta configurada) y medición puntual de búsqueda.
- **Capacidad:** Seguimiento manual del plan gratuito en Render/Neon y conteo de registros del catálogo (sin alerta automática de memoria M7).
- **Aplicaciones:** Verificación funcional por endpoint tras cada despliegue (M6) y flujo de comprobantes hacia SUNAT (`FacturadorSunat`, M10).
- **Registros:** Bitácora persistente en `eventos_operacion` consultable en `/admin/eventos` (M12) y canal `audit`.
- **Experiencia de usuario:** Errores de cliente por versión en Sentry (`botica-frontend`) y analítica anónima de navegación en PostHog (`docs/OBSERVABILIDAD.md`). *(El monitoreo de red queda delegado a Vercel, Render y Neon).*

@@FIGURA:DG-01.png|Arquitectura de monitoreo activo y pasivo de Botica San Juan.@@

Como parte de la estrategia de monitoreo pasivo de experiencia de usuario, la aplicación pública desplegada en `botica-san-juan.vercel.app` registra eventos de navegación y vistas de página en PostHog a partir del tráfico real. La instrumentación opera exclusivamente con identificadores anónimos de sesión y sin captura de información personal identificable (PII), de modo que no se transmiten correos electrónicos, nombres ni datos clínicos, permitiendo observar flujos de uso y rutas visitadas en producción sin exponer la privacidad de los clientes.

@@FIGURA:S18-08-posthog-anonimo.png,26-posthog-eventos-prod.png|Registro de navegación anónima en PostHog sobre el entorno de producción botica-san-juan.vercel.app sin envío de datos personales.@@

### 29.3. Matriz de indicadores, umbrales y estado real (v0.9.0)

| # | Indicador | Preventivo | Crítico | Herramienta | Estado real | Acción ante alerta |
|---|---|---|---|---|---|---|
| **M1** | Disponibilidad (`GET /api/salud`) | < 99,5 % (7 d) | 2 fallos seguidos o < 99 % mes | Better Stack / `healthcheck_monitor.ps1` | **Activo** (cada 3 min, desde 24-11-2026) | Verificar `/api/salud`, logs Render y abrir P1 |
| **M2** | Latencia API (`p95`, 15 min) | > 800 ms | > 1 500 ms | Sentry Performance | **Instrumentado** (sin regla) | Revisar trazas lentas en Sentry Performance |
| **M3** | Latencia búsqueda (`p95`) | > 1 000 ms | > 2 000 ms | Prueba de carga | **Sin medir** (RNF03) | Ejecutar perfilado de consultas en catálogo |
| **M4** | Tasa de error `5xx` (15 min) | > 0,5 % | > 1 % o cualquier `5xx` público | Sentry / logs Render | **Instrumentado** (sin regla) | Inspeccionar traza `5xx` en Sentry y Render |
| **M5** | Errores cliente por *release* | > 5 nuevos (24 h) | > 1 % sesiones | Sentry (`botica-frontend`) | **Activo** (sin umbral) | Revisar *release* en Sentry y evaluar *rollback* |
| **M6** | Coherencia post-despliegue | Respuesta ≠ esperada | Ídem + `update_failed` | Verificación HTTP | **Manual** (tras INC-01) | Abrir incidente P1 y revisar despliegue |
| **M7** | Memoria del proceso | > 70 % límite | > 90 % (15 min) u OOM | Panel Render | **Sin medir** | Revisar consumo en Render y reiniciar servicio |
| **M8** | Consultas SQL por petición | > 15 consultas | > 40 o patrón N+1 | Perfilado SQL | **Sin medir** | Analizar consultas N+1 y optimizar índices |
| **M9** | Éxito del respaldo diario | 1 fallo en 7 d | 2 seguidos o drill fallido | Workflow `backup-diario.yml` | **Activo** (respaldo diario y alerta por correo) | Revisar log del workflow y re-ejecutar |
| **M10** | Comprobantes SUNAT | < 99 % aceptados | < 97 % o 3 rechazos iguales | `FacturadorSunat` | **Medible** (`SUNAT_MODE=simulado`) | Reintentar envío CDR y revisar microservicio SUNAT |
| **M11** | Pruebas automatizadas CI | Cualquier fallo | Rojo en `main` | GitHub Actions | **Activo** (bloquea despliegue) | Corregir falla antes de fusionar a `main` |
| **M12** | Eventos `error` en bitácora | > 10 en 24 h | > 50 en 24 h o 5 iguales/h | `/admin/eventos` | **Activo** (revisión manual) | Filtrar código en `/admin/eventos` y escalar |

**Segmentación (M2, M4, M7, M8):** Mostrador POS aplica **la mitad** del umbral base; Catálogo público, el **base**; Panel admin, **el doble**; Procesos de fondo se controlan por tasa de error y cola.

**Impedimento del 99 % (RNF05):** La capa gratuita de Render suspende la instancia tras **15 minutos sin tráfico** (~50 s de arranque en frío). Un sondeo cada 3–5 minutos mantiene despierta la instancia y fabrica disponibilidad en lugar de medirla; por ello, el **99 %** se declara **no verificable en la infraestructura actual** y sujeto a un plan de pago.

El monitoreo activo externo ejecuta un sondeo HTTP `GET /api/salud` cada tres minutos desde fuera de la infraestructura de Render, descomponiendo la latencia de cada verificación en resolución DNS (*name lookup*), conexión TCP, *handshake* TLS y transferencia de respuesta. Este desglose permite contrastar en tiempo real la disponibilidad frente a los umbrales de la matriz **M1** (< 99,5 % preventivo o dos fallos seguidos crítico), distinguir demoras de red o TLS de la latencia propia de la API (**M2**) y detectar errores `5xx` públicos (**M4**), aunque el sondeo periódico evita la suspensión gratuita y vuelve no verificable el 99 % real.

@@FIGURA:S18-14-betterstack-config.png,S18-07-betterstack-fases.png|Configuración del monitor externo en Better Stack sobre GET /api/salud con frecuencia de tres minutos, regiones y escalamiento por alerta.@@

### 29.4. Prueba controlada de caída y alerta

Para comprobar que el monitoreo detecta una caída real sin tocar producción, el 30-11-2026 se detuvo la API en el entorno de pruebas local (`php artisan serve` en `127.0.0.1:8083`, base PostgreSQL 16 local) mientras `infra/monitoring/healthcheck_monitor.ps1` la vigilaba cada 10 s con el umbral crítico de **M1** (alerta tras 2 fallos seguidos sobre `/api/health` y `/api/health/db`). Antes de la prueba el script hacía una sola comprobación y, con el servidor apagado, terminaba con una excepción sin llegar a alertar; se le añadió el modo de vigilancia (`-IntervaloSeg`), que trata la falta de respuesta como fallo y registra cada comprobación con marca de tiempo. Bitácora literal: `docs/evidencias/monitoreo/MON-01-prueba-caida-local.log`.

| Hito | Hora (UTC−5) | Desde la detención |
|---|---|---|
| API local detenida | 22:11:43.343 | 0 s |
| Primer fallo detectado | 22:11:56.494 | 13,2 s |
| **ALERTA** (2 fallos seguidos) | 22:12:10.593 | **27,3 s** |
| Servicio levantado (primer `200`) | 22:12:26.560 | 43,2 s |
| **RECUPERADO** registrado por el monitor | 22:12:35.252 | 51,9 s (8,7 s tras volver) |

El monitor tardó **27,3 s en detectar la falla y alertar**, cerca del máximo esperado para este umbral (dos intervalos de 10 s más los tiempos de espera de conexión, porque la detención ocurrió justo después de una comprobación correcta), y del mismo orden que la alerta real de Sentry por correo (27 s). La alerta quedó en consola y bitácora; el aviso a un canal externo está disponible con `-WebhookUrl`, que no se configuró en la prueba. En producción la detección la hace Better Stack cada 3 min con 1 min de confirmación, de modo que una caída tarda hasta unos 4 min en abrir incidente.

@@FIGURA:S18-15-monitor-caida-local.png|Bitácora del monitor durante la prueba de caída controlada: tres comprobaciones correctas, fallos, alerta a los 27,3 s de detener la API y recuperación al volver el servicio.@@

---

## 30. Gestión de eventos de operación (`EventoOperacion`)

Los eventos de negocio e infraestructura se registran mediante `App\Models\EventoOperacion` (`botica-san-juan-backend/app/Models/EventoOperacion.php`) en la tabla `eventos_operacion`, con espejo local en caja (`src/offline/bitacora.ts`) y consulta en `/admin/eventos` (`GET /api/eventos`, protegido por middleware `admin` y enmascarado con `Depurador::texto`).

### 30.1. Niveles reales y mapeo de `CRITICAL` y `RECOVERY`

`EventoOperacion` define exactamente **tres niveles**: `NIVEL_INFO = 'info'`, `NIVEL_AVISO = 'warning'` y `NIVEL_ERROR = 'error'`.
- **Nivel `CRITICAL`:** No existe como constante en `EventoOperacion`. Los eventos críticos se registran con nivel **`error`** y un **`codigo` estable** de alto impacto (p. ej. `PAGO_RECIBIDO_PEDIDO_ANULADO`, `SUNAT_ENVIO_FALLIDO`, `CORREO_TRANSPORTE_INVALIDO`), escalando a incidente mediante el umbral **M12** (`> 50` en 24 h o `5` del mismo código en 1 h) o por alertas de **Sentry** para excepciones no controladas.
- **Nivel `RECOVERY / OK`:** Tampoco existe como fila en `eventos_operacion`. Se evidencia operativamente cuando el sondeo de `GET /api/salud` vuelve a responder `200` (`ok: true`), Better Stack cambia el monitor a **`Up`** o Sentry marca la incidencia como resuelta.

### 30.2. Ejemplos reales trazados en el sistema

| Evento (`codigo`) | Nivel | Origen (clase / servicio) | Acción automática o humana |
|---|---|---|---|
| `CORREO_ENVIADO` | `info` | `CorreoTransaccional` | Registro silencioso de entrega aceptada por Resend (`Status 200`). |
| `SYNC_VENTA_CREADA` | `info` | `SincronizacionVentasService` | Persiste venta offline con correlativo oficial; sin intervención. |
| `IMPORTACION_INVENTARIO` | `info` | `ImportadorInventarioService` | Registra resumen de filas, productos y lotes cargados. |
| `SUNAT_CDR_RECIBIDO` | `info` | `FacturadorSunat` | Guarda constancia CDR aceptada en el comprobante. |
| `SYNC_VENTA_DUPLICADA` | `warning` | `SincronizacionVentasService` | Ignora reenvío idempotente por `uuid_local` sin duplicar pedido. |
| `SYNC_STOCK_INSUFICIENTE` | `warning` | `SincronizacionVentasService` | Acepta venta offline y crea incidencia para revisión de inventario. |
| `SYNC_VENTA_RECHAZADA` | `error` | `SincronizacionVentasService` | Rechaza venta inválida sin abortar el lote; revisión en `/admin/eventos`. |
| `PAGO_RECIBIDO_PEDIDO_ANULADO` | `error` *(crítico)* | `PagoService` | Registra conflicto de pago sobre pedido anulado; requiere devolución manual. |
| `SUNAT_ENVIO_FALLIDO` | `error` *(crítico)* | `FacturadorSunat` | Mantiene comprobante en `pendiente` para reintento y revisión técnica. |
| `CORREO_TRANSPORTE_INVALIDO` / `CORREO_FALLIDO` | `error` *(crítico)* | `CorreoTransaccional` | No aborta la operación principal; exige revisar configuración SMTP/Resend. |
| Sondeo `/api/salud` → `200` / Monitor `Up` | `recovery / ok` *(externo)* | Better Stack / Sentry | Confirma retorno del servicio; el operador verifica causa y cierra el incidente. |

En producción (23–24 de noviembre de 2026) se verificaron **4** `CORREO_ENVIADO` respaldados por `POST /emails` (`200`) en Resend, además de captura real de excepciones en Sentry (`botica-frontend` y `botica-backend`, con notificación por correo en **27 s** ante error provocado) y vistas anónimas en PostHog. Al probar en Sentry se detectó un defecto menor abierto: un ID fuera de rango `bigint` en `/api/catalogo/{producto}` devuelve `500` en lugar de `404`.

@@FIGURA:S18-03-admin-eventos.png,EF-02-bitacora.png|Visor de eventos de operación en /admin/eventos (tabla eventos_operacion).@@

@@FIGURA:S18-05-sentry.png,25-sentry-observabilidad-prod.png|Incidencias y trazas recibidas en Sentry en producción.@@

@@FIGURA:28-sentry-alerta-correo-prod.png|Alerta automática de Sentry recibida por correo electrónico.@@

@@FIGURA:21-resend-api-logs-200.png|Registro de llamadas POST /emails (Status 200) en la API de Resend.@@

Al contrastar la bitácora interna con la bandeja de destino en Gmail, se comprueba que los cuatro envíos de prueba generaron eventos `CORREO_ENVIADO` en `EventoOperacion` y fueron aceptados como entregados (`200`) por la API de Resend. Sin embargo, mientras los correos de bienvenida y de pedido registrado ingresaron a Recibidos, los mensajes de confirmación de correo y de recuperación de contraseña —que incluyen enlaces de acción— fueron clasificados en Spam debido al uso del remitente compartido `onboarding@resend.dev` sin dominio propio verificado; la acción correctiva es configurar un dominio con registros SPF y DKIM.

@@FIGURA:S18-09-gmail-mosaico.png,19-gmail-recibidos.png|Comparativa en Gmail (Recibidos frente a Spam) de los cuatro correos transaccionales entregados por Resend mediante el remitente compartido.@@

---

## 31. Gestión de incidentes (ITIL 4)

### 31.1. Matriz Impacto × Urgencia (P1–P4), roles y tiempos de respuesta

| Impacto \ Urgencia | Alta (detiene operación / bloquea pago) | Media (degrada función con alternativa) | Baja (cosmético / documentación) |
|---|---|---|---|
| **Alto** (todos los usuarios / flujo crítico) | **P1 · Crítica** (atención inmediata; contención ≤ 15 min) | **P2 · Alta** (mismo día) | **P3 · Media** (siguiente iteración) |
| **Medio** (un flujo o subconjunto) | **P2 · Alta** (mismo día) | **P3 · Media** (siguiente iteración) | **P4 · Baja** (planificada) |
| **Bajo** (sin bloqueo operativo) | **P3 · Media** (siguiente iteración) | **P4 · Baja** (planificada) | **P4 · Baja** (planificada) |

En la operación del proyecto, los tres roles del ciclo de vida del incidente recaen en mi persona (Christopher Rafaile) como responsable de operación, con entrada desde alertas de Better Stack o Sentry por correo electrónico, verificación manual post-despliegue y reportes de usuario:

@@TABLA:Roles en el ciclo de atención de incidentes@@
| Rol | Quién | Qué hace | Herramienta |
|---|---|---|---|
| **Recibe** | Christopher Rafaile (responsable de operación) | Registra el ticket, clasifica impacto × urgencia (P1–P4) y asigna código `INC-2026-NNN`. | Alerta Better Stack / Sentry (correo), verificación manual o reporte de usuario; GitHub Issues |
| **Atiende** | Christopher Rafaile (responsable de operación) | Diagnostica causa raíz en logs y despliegues, implementa corrección (PR) y prueba preventiva. | Logs Render, Sentry, PostgreSQL, GitHub PR |
| **Cierra** | Christopher Rafaile (responsable de operación) | Verifica restauración HTTP y funcional en producción y cierra el ticket con su evidencia. | Verificación HTTP, CI y GitHub Issues |

@@FIGURA:DG-02.png|Flujo de atención de incidentes en 10 etapas (ITIL 4).@@

### 31.2. Registro de incidentes reales (`INC-2026-001` a `INC-2026-003`)

Los tres incidentes reales de producción se documentaron originalmente en `docs/GESTION-DE-INCIDENTES.md` y `docs/evidencias/pulido-checkout-oauth-pos/LEEME.md`, y **se registraron formalmente a posteriori en GitHub Issues el 30-11-2026** (etiqueta `incidente`, tickets **#83**, **#84** y **#85**, todos en estado **Cerrado**) reconstruyendo las horas exactas (UTC−5) a partir de los estados de despliegue de GitHub/Render, commits y PR:

| Campo | `INC-2026-001` (Ticket **#83**) | `INC-2026-002` (Ticket **#84**) | `INC-2026-003` (Ticket **#85**) |
|---|---|---|---|
| **Prioridad** | **P1** (servía versión obsoleta sin alertas) | **P2** (fallaba ruta pública; catálogo y POS operativos) | **P2** (fallaba pago web; mostrador operativo) |
| **Componente** | Despliegue · API Laravel en Render | API pública · catálogo | Portal cliente · checkout `/cart` · CORS |
| **Responsable** | Christopher Rafaile (recibe / atiende / cierra) | Christopher Rafaile (recibe / atiende / cierra) | Christopher Rafaile (recibe / atiende / cierra) |
| **Registro / detección** | 04-11-2026 ~00:12 (verificación manual tras release #35 fallido `ad623d8` a las 00:11:56); ticket #83 el 30-11-2026 | 03-11-2026 ~23:30 (verificación de endpoints SOA); ticket #84 el 30-11-2026 | 19-11-2026 < 23:10 (al pagar en `/cart`: «Sin conexión con el servidor»); ticket #85 el 30-11-2026 |
| **Restauración** | 04-11-2026 00:24:17 (despliegue `63b71d7` en `success`; ~12 min) | 04-11-2026 00:24:17 (PR #32 integrado 03-11 23:35:25; publicado en `63b71d7` tras fallar #35) | 19-11-2026 23:21:04 (release #62 `v0.7.0`, despliegue `6de4532` en `success`) |
| **Cierre** | 04-11-2026 00:24 (`/api/catalogo` 200, `/docs/v1` 200) | 04-11-2026 00:24 (`/api/productos/destacados` 404 en producción) | 19-11-2026 23:21 (preflight verificado de nuevo el 30-11-2026) |
| **Causa** | `before_send` de Sentry como *closure* en `config/sentry.php`; `php artisan config:cache` fallaba con `Closure::__set_state()` y Render conservaba la versión previa (`/api/salud` en 200). | `GET /api/productos/destacados` caía en `productos/{producto}` sin restricción numérica y PostgreSQL devolvía `500`. | El preflight CORS omitía la cabecera `Idempotency-Key` usada en cobros; sin credenciales Izipay el error tampoco era claro. |
| **Solución (PR)** | Clase invocable `App\Support\Observabilidad\FiltroDeEnvio` con `__set_state()` (**PR #36**, commit `63b71d7`). | `->whereNumber('producto')` en lectura y escritura (`PUT`/`PATCH`/`DELETE`) para evitar `405`, más `/api/catalogo/destacados` (**PR #32**). | Permitir `Idempotency-Key` en `config/cors.php` y responder `409` claro sin credenciales Izipay (**PR #61**, commit `1fa1971`, release #62). |
| **Verificación** | Despliegue `63b71d7` `live`; `/api/catalogo` y `/docs/v1` en `200`; `DepuracionSentryTest::test_la_configuracion_se_puede_cachear`; vigente al 30-11-2026. | `/api/productos/destacados` 500→404, `/api/catalogo/destacados` 200 (`SOA-08`); `CatalogoPublicoTest::test_una_palabra_en_lugar_de_un_id_no_revienta`; vigente al 30-11-2026. | Preflight `OPTIONS /api/pagos/izipay/token` desde Vercel → `200` con `Idempotency-Key` (30-11-2026); prueba `CorsPagosTest`. |

@@FIGURA:S18-10-github-incidentes.png|Lista de los tres incidentes reales cerrados (#83 INC-2026-001, #84 INC-2026-002 y #85 INC-2026-003) registrados en GitHub Issues con etiqueta incidente.@@

### 31.3. Modelo de comunicación en 3 fases

1. **Recepción:** Se registra el ticket (`INC-2026-NNN`), se confirma prioridad (P1–P4) y servicio afectado al propietario/usuario reportante.
2. **Seguimiento:** Se comunican avances de diagnóstico, impacto y alternativa operativa (p. ej. uso del POS offline), actualizando la página pública `https://botica-san-juan.betteruptime.com` cuando aplica.
3. **Resolución:** Se notifica la restauración verificada del servicio, la causa raíz, la prueba preventiva incorporada y el cierre formal del incidente.

---

## 32. Continuidad operativa, respaldos y DRP

### 32.1. Distinción BCM, ITSCM y DR

| Disciplina | Propósito | Aplicación en Botica San Juan |
|---|---|---|
| **BCM** (Continuidad del negocio) | Mantener las actividades esenciales de la botica ante fallas. | Atención en mostrador mediante POS offline (IndexedDB) y nota interna `NV-*`. |
| **ITSCM** (Continuidad del servicio de TI) | Sostener y recuperar los servicios tecnológicos que soportan el negocio. | Política `docs/CONTINUIDAD_OPERATIVA.md`, monitoreo, umbrales, roles y simulacros. |
| **DR** (Recuperación ante desastres) | Restaurar infraestructura, aplicaciones y datos tras interrupción grave. | Restauración de PostgreSQL (`restore_postgres.ps1`), redespliegue en Render/Vercel y validación. |

### 32.2. Análisis de impacto al negocio (BIA)

Los límites globales comprometidos son **RTO ≤ 60 min** y **RPO ≤ 24 h**. El desglose por servicio corresponde al **objetivo propuesto** en este plan:

| Servicio crítico | Impacto si cae | Prioridad | RTO objetivo | RPO objetivo | Dependencias | Alternativa operativa |
|---|---|---|---|---|---|---|
| Venta en mostrador (POS) | Detiene venta presencial | P1 | 15 min | 0 (cola local) | IndexedDB local, API Render | POS offline con UUID v4 e idempotencia |
| Base de datos PostgreSQL | Sin catálogo, stock ni boletas | P1 | 60 min | 24 h | Neon PostgreSQL 16, `backup-diario.yml` | Restauración desde respaldo |
| API Backend (Render) | Portal y panel sin servicio | P1 | 60 min | No aplica | Render, Neon PostgreSQL, Resend | Reactivar despliegue previo en Render |
| Portal cliente (Vercel) | Sin pedidos web | P2 | 60 min | No aplica | Vercel CDN, API Render | Atención presencial y WhatsApp |
| Comprobantes SUNAT | Emisión diferida | P2 | 24 h | 24 h | API Render, OSE-Greenter (simulado) | Quedan en `pendiente` y se reenvían |
| Correo transaccional | Sin avisos ni recuperación | P3 | 24 h | No aplica | API Render, Resend SMTP | Operación continúa (`CORREO_FALLIDO`) |
| Archivos subidos (Render) | Pérdida al redesplegar | P2 | No cubierto | No cubierto | Disco local de Render | Trabajo futuro: S3 / Cloudflare R2 |

### 32.3. Plan de recuperación ante desastres (DRP — 10 componentes)

| # | Componente | Definición en Botica San Juan |
|---|---|---|
| 1 | **Objetivo y alcance** | Recuperar API Laravel, Frontend Vue y base PostgreSQL ante caída Sev-1/P1 o corrupción de datos. |
| 2 | **Criterios de activación** | 2 sondeos fallidos en `/api/salud` (10 min), BD inaccesible o pérdida de integridad; declara el administrador técnico. |
| 3 | **Responsables** | Primario: Administrador técnico backend; Secundario: Soporte de operaciones; Escalamiento: Propietario de la botica. |
| 4 | **Inventario y dependencias** | Vercel (Frontend), Render (API), Neon (PostgreSQL 16), GitHub (`main`), `infra/backup/` y `infra/monitoring/`. |
| 5 | **RTO y RPO** | Global: **RTO ≤ 60 min**, **RPO ≤ 24 h** (ver BIA por servicio en 32.2). |
| 6 | **Procedimientos** | Confirmar con `/api/salud` y `/api/health/db` → registrar incidente → restaurar en `botica_staging` → restaurar base → redesplegar commit estable. |
| 7 | **Comunicaciones** | Aviso directo al propietario para activar contingencia POS offline y estado público en Better Stack. |
| 8 | **Validación** | Verificar `GET /api/salud` (`200`), conteo de filas (`productos`, `lotes`, `pedidos`) y smoke test post-despliegue. |
| 9 | **Retorno a operación normal** | Sincronizar cola del POS (`POST /api/v1/ventas/sincronizar`), exportar logs y cerrar incidente. |
| 10 | **Pruebas y mantenimiento** | Simulacros ejecutados: local con `infra/backup/run_restore_drill_postgres.ps1` (`CON-01`) y en la nube sobre una rama temporal de Neon (`CON-04`). Se repiten mensualmente y tras cambios mayores de arquitectura. |

@@FIGURA:DG-03-rto-rpo.png|Línea de tiempo de recuperación (RTO y RPO) aplicada a Botica San Juan.@@

@@FIGURA:DG-04-arquitectura-operacion.png|Arquitectura de operación: despliegue, monitoreo y respaldos/DRP.@@

### 32.4. Plan de respaldos (regla 3-2-1) y simulacro de restauración

| Regla 3-2-1 | Exigencia | Situación actual (v0.9.0) | Brecha |
|---|---|---|---|
| **3 copias** | Original + 2 copias | Base en Neon (+ PITR 6 h) + copia diaria cifrada en GitHub (`backup-diario.yml`) + copia local (`backup_postgres.ps1`) | Retención de 14 días en artefactos; sin histórico > 14 días |
| **2 medios** | Dos soportes distintos | Nube gestionada (Neon) + artefacto cifrado en GitHub Actions y disco local | Cumplido automáticamente cada día |
| **1 fuera de sitio** | Copia externa | Artefacto diario cifrado AES-256 fuera de Neon (GitHub Actions, 14 días) | Trabajo futuro opcional: réplica a S3 / R2 para archivo de largo plazo |

**Automatización del respaldo diario:** El workflow `.github/workflows/backup-diario.yml` automatiza el respaldo diario mediante disparo `schedule` (`cron: '0 8 * * *'`, 03:00 hora de Perú) y `workflow_dispatch` para corridas manuales. Cada ejecución corre `pg_dump` 16 sobre la base de producción en **Neon** (formato custom, esquema `public`), valida la estructura con `pg_restore --list` y verifica el conteo de productos. Al tratarse de un repositorio público, el archivo se cifra con **AES-256** (GPG simétrico) antes de salir del *runner*; la cadena de conexión (`NEON_DATABASE_URL`) y la frase de cifrado (`BACKUP_PASSPHRASE`) residen como **secretos de GitHub** y nunca se imprimen. El respaldo cifrado se publica como artefacto con **retención de 14 días** (`retention-days: 14`), dejando tamaño, huella SHA-256, duración y total de productos en el resumen de la corrida. La restauración sigue la secuencia documentada: descargar artefacto → `gpg -d` → `pg_restore`. Este flujo complementa Neon PITR (historial de 6 h en el plan gratuito) y `infra/backup/backup_postgres.ps1` para el entorno local, consolidando la regla 3-2-1 y cubriendo el RPO de 24 h (el antiguo issue #80 permanece cerrado como `not_planned`, pues la automatización se resolvió mediante este workflow).

@@FIGURA:S18-11-backup-programado.png|Configuración del workflow backup-diario.yml con ejecución diaria a las 03:00 (hora de Perú) y retención de 14 días.@@

**Primera corrida real:** el 30-11-2026 a las 22:09 (hora de Perú) se disparó el workflow a demanda sobre `main` (corrida #1, commit `6bfd535`). Terminó en **Success en 53 s**, con los cinco pasos en verde (secretos, cliente PostgreSQL 16, volcado validado y cifrado, y guardado), y dejó el artefacto cifrado `respaldo-neon-20261130-220932` de **57,2 KB**, que GitHub conserva hasta el 15-12-2026 (14 días). Desde entonces el disparo `schedule` lo repite cada día a las 03:00.

@@FIGURA:S18-12-backup-corrida-ok.png|Primera corrida real del respaldo diario en GitHub Actions: estado Success en 53 s y artefacto cifrado de 57,2 KB con su huella SHA-256.@@

@@TABLA:Comparativa Antes, Pérdida y Después de los simulacros de restauración (CON-01 y CON-04)@@
| Fase | CON-01 · PostgreSQL 16 local | CON-04 · Neon PITR (nube) |
|---|---|---|
| **Antes** (registros y huella de partida) | `04-11-2026 16:10` (Lima): `botica_san_juan` → `botica_staging`; `884` productos, `5` filas en `digemid_catalogos`, `50` pedidos, `9` usuarios; respaldo `0,16 MB` (`0,19 s`), SHA-256 `3C2D1D6C2811…`. | `28-11-2026 23:04:58–23:05:47 UTC` en rama temporal `br-royal-bread-aryulixi` (desde `production`, LSN `0/8AF1BB0`, ~`16 MB`): `884` productos (MD5 `786f60e5a42776d9678d75dba5b7d620`), `886` lotes (MD5 `0239327028174b86bca375ba39f2687e`), `4 509` unidades, `62` migraciones. |
| **Pérdida simulada** (qué se borró y cómo) | En `botica_staging` (tras confirmar que `RESTRICT` en `pedido_detalle_lotes` impide borrar productos con ventas): borrado de `5 → 0` filas en `digemid_catalogos`. | `23:05:48 UTC`: `TRUNCATE TABLE lotes, productos CASCADE` en la rama temporal; detección a las `23:05:49.430 UTC` (`0` productos, `0` lotes). |
| **Después** (registros recuperados y verificación) | Restauración en `0,74 s`: `5/5` filas en `digemid_catalogos`, `884/884` productos, `50` pedidos, `9` usuarios (`recuperacion_correcta: true`). | PITR a `23:05:44 UTC` (rama `br-late-frost-ar3v1aw7`, `23:06:08.830 UTC`, `11,8 s` técnicos): `884` productos, `886` lotes, `4 509` unidades, `62` migraciones y MD5 idénticos; `production` intacta (`23:06:22.542 UTC`). |
| **RTO medido vs. objetivo ≤ 60 min** | `0,93 s` (`0,19 s` respaldo + `0,74 s` recuperación) vs. `3 600 s` | `19,4 s` (detección → datos verificados) vs. `3 600 s` |
| **RPO / datos perdidos vs. objetivo ≤ 24 h** | `0` filas perdidas en el ensayo; en producción requiere `backup-diario.yml`. | `0 filas` (ventana PITR de `6 h`; más allá rige `backup-diario.yml`). |
| **Cumple** | Sí (límite: base local de `0,16 MB`). | Sí (límite: no se apuntó la API a la rama restaurada para no tocar `production`). |

Ambos simulacros cumplen **RTO ≤ 60 min** y **RPO ≤ 24 h**, y el respaldo diario automático (`backup-diario.yml`) mantiene el RPO de 24 h en producción.

@@FIGURA:CON-04-simulacro-neon.png|Simulacro de restauración en Neon PostgreSQL sobre una rama temporal: daño, restauración a un punto en el tiempo y verificación por huella.@@

### 32.5. Reducción de interrupciones y prueba de conmutación

La arquitectura reduce el impacto de interrupciones mediante dos capas desacopladas de contingencia:

- **Vercel CDN:** El frontend (portal cliente y POS) se distribuye desde la red de borde de Vercel; si la API en Render cae o reinicia, la aplicación web sigue cargando.
- **Conmutación del POS a modo offline:** Ante pérdida de red o caída de la API, la caja sigue cobrando con el catálogo maestro en **IndexedDB** (descarga incremental por `updated_at`, con precios y presentaciones, sin stock) y una **cola idempotente** en `src/stores/offline.ts`. Cada venta genera un identificador **UUID v4** (`pedidos.uuid_local` con índice `UNIQUE`) y un ticket interno de contingencia (`NV-*`). Al volver la conexión, `sincronizar()` envía la cola en tandas de hasta 50 ventas a `POST /api/v1/ventas/sincronizar`: el servidor procesa cada venta en transacción propia, emite el correlativo oficial, marca `duplicada` como éxito idempotente y registra incidencias si el stock no alcanza (`docs/ARQUITECTURA-OFFLINE.md`). Los atrasos emiten aviso a las 24 h (`warning`) y alerta a las 48 h (`error`).

@@FIGURA:DG-05-conmutacion.png|Arquitectura de conmutación y resincronización idempotente del punto de venta entre IndexedDB y la API.@@

**Prueba de conmutación:** En `botica-san-juan-frontend/` existen pruebas unitarias de store con Vitest (`src/stores/__tests__/offline.spec.ts`), pero no un ensayo E2E automatizado de red; por ello se ejecutó un **ensayo manual guiado** sobre entorno local (`docs/ARQUITECTURA-OFFLINE.md`, sección 11) con capturas en `docs/evidencias/E2E-offline/` (`OFF-01` a `OFF-04`):

1. **Corte de red (`offline`):** El indicador cambia a «Sin conexión» en ámbar sin desplazar la interfaz.
2. **Ventas en contingencia:** Dos cobros por teclado emiten `NV-000001` (S/ 9,00) y `NV-000002` (S/ 6,50), acumulando 2 ventas en cola.
3. **Reconexión y sincronización:** Al volver la línea, la cola se envía sola, queda en cero y genera los correlativos `B001-00000035` y `B001-00000036`.
4. **Idempotencia:** El reenvío del mismo UUID devuelve `duplicada` sin crear pedidos ni comprobantes adicionales.

@@FIGURA:S18-13-conmutacion-offline.png|Secuencia de la prueba de conmutación offline en cuatro pasos: corte de red, ventas en contingencia, reconexión y cola en cero.@@

**Limitaciones reales:** Una sola instancia gratuita en Render (suspensión tras 15 min sin tráfico, ~50 s de arranque) y una sola base en Neon continúan siendo **punto único de fallo** del portal web; además, el modo offline protege la venta en mostrador, no el portal ni los pagos en línea.

---

## 33. Resultados finales y matriz de requerimientos

### 33.1. Cierre cuantitativo (v0.9.0, 24-11-2026)

| Dimensión | Resultado verificado |
|---|---|
| Pruebas automatizadas | **743** en total (**526** backend con **1 764** aserciones + **217** frontend) |
| Esquema de base de datos | **62** migraciones versionadas y reversibles en PostgreSQL 16 |
| Catálogo en producción | **884** productos (**194** con fotografía real servida con `200`; 195 en local) |
| Contrato API pública | **OpenAPI 0.9.0** (OpenAPI 3.1 en Scalar / Stoplight) |

@@FIGURA:S18-02-app-vercel.png,EF-07-catalogo.png|Portal web en producción (botica-san-juan.vercel.app) operando en v0.9.0.@@

@@FIGURA:EF-03-alertas-fefo.png|Alertas de inventario y control de lotes FEFO en el panel administrativo.@@

### 33.2. Matriz de requerimientos funcionales y no funcionales (Tablas 7 y 8 del APF1)

- **Requerimientos funcionales (13 implementados, 2 parciales, 0 pendientes):** Implementados **RF02** (usuarios/roles), **RF03** (productos), **RF04** (carga masiva CSV/Excel), **RF06** (FEFO), **RF07** (inventario automático), **RF08** (venta fraccionada), **RF09** (alertas stock/vencimiento), **RF10** (proveedores/compras), **RF11** (DIGEMID), **RF12** (facturación SUNAT en modo simulado), **RF13** (tablero), **RF14** (exportación CSV) y **RF15** (bitácora y auditoría). **Parciales:** **RF01** (MFA implementado, no activado en cuenta admin de producción) y **RF05** (búsqueda funcional; falta prueba de carga p95).
- **Requerimientos no funcionales:** **RNF01** Verificado (`AutorizacionRolTest`, 401/403); **RNF02** Parcial (bcrypt verificado; usa `RateLimiter` 5 intentos/min en lugar de bloqueo de cuenta); **RNF03** Trabajo futuro (sin prueba de carga p95); **RNF04** Parcial (verificado en 1280×720 y 1440×950 sin matriz formal); **RNF05** Trabajo futuro (≥ 99 % no verificable en capa gratuita de Render); **RNF06** Implementado (`DB::transaction` + `lockForUpdate` + `RESTRICT`); **RNF07** Parcial (62 migraciones, CI con pruebas/`vue-tsc`/secretos; falta Pint/PHPStan/ESLint en CI); **RNF08** Implementado (simulacros con **RTO = 0,93 s** en PostgreSQL 16 local y **19,4 s** en Neon; respaldo diario automático cifrado con `backup-diario.yml` a las 03:00 hora de Perú y retención de 14 días, cubriendo el RPO de 24 h).
- **Limitación declarada en correos (23-11-2026):** Con `onboarding@resend.dev` (sin dominio propio verificado), Resend solo entrega al titular de la cuenta; Gmail envió confirmación y recuperación a Spam.
- **Respaldo de evidencias operativas:** Las capturas de cierre, sondeo externo por fases, analítica anónima y entregas de correo respaldan los RNF de disponibilidad, observabilidad y notificación en los apartados 26.1, 26.2.2, 26.2.3 y 26.3.2.

---

## 34. Conclusiones y recomendaciones

### 34.1. Conclusiones del proyecto

**Qué funcionó:**

- Alerta de Sentry por correo en **27 s** ante excepción provocada (26.3.2).
- Detección de caída del monitor local en **27,3 s** (26.2.4).
- Recuperación verificada: **RTO 19,4 s** en Neon (`CON-04`) y **0,93 s** en local (`CON-01`, 26.5.4) con **0 filas perdidas**; las llaves `RESTRICT` impidieron borrar productos con ventas (`CON-03`).
- **743** pruebas automatizadas en verde (**526** backend, **217** frontend; 26.6.1), incluida `DepuracionSentryTest::test_la_configuracion_se_puede_cachear` (26.4.2, `INC-2026-001`).
- Conmutación del POS offline: **2 ventas** en contingencia (`NV-000001`, `NV-000002`) y cola en **0** al reconectar (26.5.5).
- **CLS 0,015** (`0,01524`) en el catálogo (`docs/EVIDENCIAS-APF2.md`).
- Respaldo diario automático cifrado con `backup-diario.yml` (26.5.4), umbrales `p95` reducidos a la mitad en mostrador (26.2.1) y **3** incidentes reales cerrados (**#83–#85**, 26.4.2).

**Qué no funcionó / limitaciones observadas:**

- Suspensión de Render a los **15 min** sin tráfico y ~**50 s** de arranque en frío, impidiendo verificar el 99 % de disponibilidad (26.2.3).
- Instancia única en Render y base única en Neon como **punto único de fallo** del portal (26.5.5).
- Gmail clasifica como **Spam** los correos de confirmación y recuperación enviados con `onboarding@resend.dev` (26.3.2, 26.6.2).
- Sin prueba de carga **p95** (`RNF03`, 26.2.3, 26.6.2).
- Detección de `INC-2026-001` (fallo de `config:cache` pese a `200` en `/api/salud`) e `INC-2026-002` por **verificación manual**, no por alerta (26.4.2).

**Qué mejoraríamos:**

- Verificar dominio propio en Resend con registros **SPF/DKIM** (**R4**, 26.7.2).
- Migrar a plan sin suspensión en Render y almacenamiento de objetos para adjuntos (**R3**, 26.7.2).
- Replicar respaldos diarios a **S3/R2** para retención > **14 días** (**R2**, 26.7.2).
- Ejecutar prueba de carga **p95** (`RNF03`), añadir linters al CI y activar **MFA** en producción (**R5**, 26.7.2).
- Automatizar la verificación post-despliegue de rutas críticas en CI (**R1**, 26.7.2).
- Completar el paso de `SUNAT_MODE=simulado` hacia `beta` y **SUNAT productiva** con OSE-Greenter y certificado `.pfx` (26.7.3).

### 34.2. Recomendaciones operativas

| N.º | Recomendación | Cierra / Mitiga |
|---|---|---|
| **R1** | Automatizar en CI la verificación post-despliegue de `/api/catalogo`, `/docs/v1` y `/api/productos/destacados` (M6). | Detección tardía de despliegues fallidos (`INC-2026-001`) |
| **R2** | Evaluar envío de respaldos a almacenamiento de objetos (S3/R2) para retención mayor a 14 días (M9). | Archivo histórico de largo plazo sobre el respaldo diario ya automatizado |
| **R3** | Migrar archivos subidos (`storage/app`) a almacenamiento de objetos y evaluar plan de pago en Render. | Disco efímero y suspensión cada 15 min (RNF05) |
| **R4** | Verificar un dominio propio en Resend (SPF/DKIM) antes de enviar correos a clientes reales. | Restricción de entrega en entorno de pruebas |
| **R5** | Añadir Pint/PHPStan y ESLint al CI, ejecutar prueba de carga `p95` (RNF03) y activar MFA en producción (RF01). | Brechas parciales en RNF07, RNF03 y RF01 |

### 34.3. Transición hacia SUNAT productiva

Hoy `SUNAT_MODE=simulado`: ningún comprobante tiene efecto tributario. El paso a `beta` y `produccion` en Render usa las variables `SUNAT_MODE`, `SUNAT_BASE_URL` y `SUNAT_TOKEN` hacia el microservicio OSE-Greenter (con `APP_ENV=production` y HTTPS), un Usuario Secundario SOL dedicado y el Certificado Digital Tributario (`.pfx`) almacenados como secretos en dicho microservicio, completando la carga con detalle de líneas e impuestos hasta obtener un CDR aceptado en SUNAT beta.
