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
| **O-F1** | Extensión excesiva del informe acumulado (111 páginas) por capturas y tablas repetidas. | Síntesis estructural de capítulos I–XXV, XXVI y anexos manteniendo los 34 puntos de la guía dentro del presupuesto de 80–90 páginas. | Documento final S18 |
| **O-F2** | Temas adelantados de semanas posteriores presentados antes de tiempo. | Reordenamiento por etapa (APF1, APF2, APF3, S18) delimitando el cierre operativo en el capítulo XXVI. | Estructura I–XXVIII |
| **O-F3** | Inconsistencias de estado entre Sprints (tiempos futuros y conteos de pruebas desactualizados). | Unificación temporal al estado final cerrado: Sprints 1–6 completados, versión **v0.9.0** en producción y brechas declaradas como trabajo futuro. | Capítulos I–XXVI |

Con las correcciones cerradas y el sistema desplegado con monitoreo externo, bitácora persistente de eventos, gestión formal de incidentes, política de respaldos y simulacro de restauración verificado, **el sistema se opera y gobierna como un servicio de TI**.

@@FIGURA:S18-01-scrum-board.png|Tablero Scrum al cierre de la Semana 18: historias HU01 a HU12 y actividades de operación en Hecho; los cuatro pendientes no planificados quedan en Product Backlog como trabajo futuro.@@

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

### 29.3. Matriz de indicadores, umbrales y estado real (v0.9.0)

| # | Indicador | Preventivo | Crítico | Herramienta | Estado real / Evidencia |
|---|---|---|---|---|---|
| **M1** | Disponibilidad (`GET /api/salud`) | < 99,5 % (7 d) | 2 fallos seguidos o < 99 % mes | Better Stack / `healthcheck_monitor.ps1` | **Activo desde 24-11-2026** (cada 3 min); sin serie histórica de 7 d / mes |
| **M2** | Latencia API (`p95`, 15 min) | > 800 ms | > 1 500 ms | Sentry Performance | **Instrumentado sin regla de alerta** |
| **M3** | Latencia búsqueda (`p95`) | > 1 000 ms | > 2 000 ms | Prueba de carga | **Sin medir** (trabajo futuro, RNF03) |
| **M4** | Tasa de error `5xx` (15 min) | > 0,5 % | > 1 % o cualquier `5xx` público | Sentry / logs Render | **Instrumentado sin regla de alerta** |
| **M5** | Errores cliente por *release* | > 5 nuevos (24 h) | > 1 % sesiones | Sentry (`botica-frontend`) | **Activo desde 24-11-2026**; sin regla por umbral ni *release* |
| **M6** | Coherencia post-despliegue | Respuesta ≠ esperada | Ídem + `update_failed` | Verificación HTTP | **Manual** (originado tras INC-01) |
| **M7** | Memoria del proceso | > 70 % límite | > 90 % (15 min) u OOM | Panel Render | **Sin medir** |
| **M8** | Consultas SQL por petición | > 15 consultas | > 40 o patrón N+1 | Perfilado SQL | **Sin medir** |
| **M9** | Éxito del respaldo diario | 1 fallo en 7 d | 2 seguidos o drill fallido | `backup_postgres.ps1` | **Parcial** (simulacro OK; cron diario inactivo) |
| **M10** | Comprobantes SUNAT | < 99 % aceptados | < 97 % o 3 rechazos iguales | `FacturadorSunat` | **Medible sin volumen real** (`SUNAT_MODE=simulado`) |
| **M11** | Pruebas automatizadas CI | Cualquier fallo | Rojo en `main` | GitHub Actions | **Activo** (bloquea despliegue) |
| **M12** | Eventos `error` en bitácora | > 10 en 24 h | > 50 en 24 h o 5 iguales/h | `/admin/eventos` | **Activo y consultable** (revisión manual) |

**Segmentación (M2, M4, M7, M8):** Mostrador POS aplica **la mitad** del umbral base; Catálogo público, el **base**; Panel admin, **el doble**; Procesos de fondo se controlan por tasa de error y cola.

**Impedimento del 99 % (RNF05):** La capa gratuita de Render suspende la instancia tras **15 minutos sin tráfico** (~50 s de arranque en frío). Un sondeo cada 3–5 minutos mantiene despierta la instancia y fabrica disponibilidad en lugar de medirla; por ello, el **99 %** se declara **no verificable en la infraestructura actual** y sujeto a un plan de pago.

@@FIGURA:S18-04-betterstack.png,24-betterstack-uptime-prod.png|Monitor externo en Better Stack sobre /api/salud en estado Up.@@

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

---

## 31. Gestión de incidentes (ITIL 4)

### 31.1. Matriz Impacto × Urgencia (P1–P4) y tiempos de respuesta

| Impacto \ Urgencia | Alta (detiene operación / bloquea pago) | Media (degrada función con alternativa) | Baja (cosmético / documentación) |
|---|---|---|---|
| **Alto** (todos los usuarios / flujo crítico) | **P1 · Crítica** (atención inmediata; contención ≤ 15 min) | **P2 · Alta** (mismo día) | **P3 · Media** (siguiente iteración) |
| **Medio** (un flujo o subconjunto) | **P2 · Alta** (mismo día) | **P3 · Media** (siguiente iteración) | **P4 · Baja** (planificada) |
| **Bajo** (sin bloqueo operativo) | **P3 · Media** (siguiente iteración) | **P4 · Baja** (planificada) | **P4 · Baja** (planificada) |

@@FIGURA:DG-02.png|Flujo de atención de incidentes en 10 etapas (ITIL 4).@@

### 31.2. Registro de incidente real (`INC-2026-001`)

| Campo | Información registrada |
|---|---|
| **Código** | `INC-2026-001` (referencia interna en repositorio: `INC-01`) |
| **Fecha y hora** | `04/11/2026` (hora exacta de detección no registrada en bitácora; atención total ~12 min) |
| **Usuario** | Operador / Verificador técnico (comprobación manual post-despliegue) |
| **Área** | Operación TI · Despliegue API en Render |
| **Descripción** | Despliegue `dep-dblbst49v7es73curfh0` falló silenciosamente en 38 s por `Closure::__set_state()` en `config/sentry.php` al ejecutar `php artisan config:cache`; Render mantuvo la versión anterior y `/api/salud` seguía respondiendo `200`. |
| **Servicio afectado** | API Backend (`botica-san-juan-api.onrender.com`) |
| **Categoría** | Despliegue / Configuración de observabilidad |
| **Impacto** | Alto: el entorno productivo servía código obsoleto de 4 días atrás sin alertas |
| **Urgencia** | Alta: rutas nuevas (`/api/catalogo`, `/docs/v1`) devolvían `404`/`403` en producción |
| **Prioridad** | **P1** |
| **Responsable** | Administrador técnico del backend |
| **Estado** | **Cerrado** |
| **Acciones** | Verificación HTTP manual, consulta de logs de Render, diagnóstico de serialización de `config:cache`, corrección en código y prueba de regresión. |
| **Solución** | Se reemplazó el closure por la clase invocable `App\Support\Observabilidad\FiltroDeEnvio` con `__set_state()` (PR **#36**, commit `e8c77e4`) y se añadió `DepuracionSentryTest::test_la_configuracion_se_puede_cachear`. |
| **Restauración** | `04/11/2026` (~12 min tras detección; despliegue `dep-dblc2k7b9u1s73b9r4fg` en estado `live`, `/api/catalogo` y `/docs/v1` en `200`). |
| **Cierre** | `04/11/2026`, con prueba de regresión automatizada en CI e incorporación del indicador **M6**. |

Otros incidentes reales cerrados en el proyecto (`docs/GESTION-DE-INCIDENTES.md` e historial de PR): **INC-02** (P2, `500` en `/api/productos/destacados` → `whereNumber('producto')`, PR #32), **Bloqueo CORS en pagos** (P1, cabecera `Idempotency-Key`, PR #62), **Redirección OAuth a `/perfil`** (P2 → `/client/perfil`, PR #61) y **Validación OpenAPI/Scramble** (P3, PR #63/#64).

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

| Servicio crítico | Impacto si cae | Prioridad | RTO objetivo | RPO objetivo | Alternativa operativa |
|---|---|---|---|---|---|
| Venta en mostrador (POS) | Detiene venta presencial | P1 | 15 min | 0 (cola local) | POS offline con UUID v4 e idempotencia |
| Base de datos PostgreSQL | Sin catálogo, stock ni boletas | P1 | 60 min | 24 h | Restauración desde respaldo |
| API Backend (Render) | Portal y panel sin servicio | P1 | 60 min | No aplica | Reactivar despliegue previo en Render |
| Portal cliente (Vercel) | Sin pedidos web | P2 | 60 min | No aplica | Atención presencial y WhatsApp |
| Comprobantes SUNAT | Emisión diferida | P2 | 24 h | 24 h | Quedan en `pendiente` y se reenvían |
| Correo transaccional | Sin avisos ni recuperación | P3 | 24 h | No aplica | Operación continúa (`CORREO_FALLIDO`) |
| Archivos subidos (Render) | Pérdida al redesplegar | P2 | No cubierto | No cubierto | Trabajo futuro: S3 / Cloudflare R2 |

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
| **3 copias** | Original + 2 copias | Base en Neon + respaldos locales con `backup_postgres.ps1` (retención **14 días**) | Ejecución a demanda; falta segunda copia automática |
| **2 medios** | Dos soportes distintos | Servicio gestionado en la nube + disco local | Cumple solo al ejecutar el script |
| **1 fuera de sitio** | Copia externa | Sin destino de objetos automatizado | Trabajo futuro: envío automático a S3 / R2 |

**Simulacro real ejecutado (`CON-01`, `CON-03`):** Se ejecutó `infra/backup/run_restore_drill_postgres.ps1` sobre **PostgreSQL 16.15 local** (`botica_san_juan` → `botica_staging`), **no sobre Neon**. Se borró intencionalmente 5 filas del padrón DIGEMID (tras verificar que las llaves `RESTRICT` impiden borrar productos con ventas en `pedido_detalle_lotes`), restaurando **5 de 5 filas** sobre un respaldo de **0,16 MB** en un **RTO medido de 0,93 s** (0,19 s respaldo + 0,74 s recuperación; 884 productos intactos). El **RPO de 24 h** queda como **trabajo futuro** hasta programar la ejecución diaria del script. *(Límite adicional: el disco de Render es efímero para adjuntos locales).*

**Simulacro en la nube sobre Neon (`CON-04`, 28-11-2026):** Se creó una rama copia de `production` y en ella se vació el catálogo con `TRUNCATE TABLE lotes, productos CASCADE`. Después se restauró con el mecanismo del proveedor, la restauración a un punto en el tiempo (*PITR*): una rama nueva desde el instante anterior al daño. La rama restaurada devolvió **884 productos, 886 lotes y 4 509 unidades con huellas MD5 idénticas** a las de antes del daño, y `production` no se tocó (se comprobó su huella al final). Las ramas temporales se eliminaron al terminar.

| Medida del simulacro en Neon | Resultado |
|---|---|
| RTO (detección → datos verificados) | **19,4 s** frente a 3 600 s comprometidos: cumple |
| Tiempo técnico de restauración | 11,8 s |
| Datos perdidos (RPO del simulacro) | 0 filas |
| Ventana de recuperación por PITR | 6 h de historial del proyecto; más allá rige el respaldo de `infra/backup/` |

Límites: la base de producción tiene solo el catálogo (unos 16 MB), así que el RTO crecerá con su tamaño, y el paso final de un incidente real (apuntar la API a la rama restaurada) no se ejecutó para no tocar producción.

@@FIGURA:CON-04-simulacro-neon.png|Simulacro de restauración en Neon PostgreSQL sobre una rama temporal: daño, restauración a un punto en el tiempo y verificación por huella.@@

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
- **Requerimientos no funcionales:** **RNF01** Verificado (`AutorizacionRolTest`, 401/403); **RNF02** Parcial (bcrypt verificado; usa `RateLimiter` 5 intentos/min en lugar de bloqueo de cuenta); **RNF03** Trabajo futuro (sin prueba de carga p95); **RNF04** Parcial (verificado en 1280×720 y 1440×950 sin matriz formal); **RNF05** Trabajo futuro (≥ 99 % no verificable en capa gratuita de Render); **RNF06** Implementado (`DB::transaction` + `lockForUpdate` + `RESTRICT`); **RNF07** Parcial (62 migraciones, CI con pruebas/`vue-tsc`/secretos; falta Pint/PHPStan/ESLint en CI); **RNF08** Parcial (simulacros con **RTO = 0,93 s** en PostgreSQL 16 local y **19,4 s** en Neon; cron diario para RPO 24 h pendiente).
- **Limitación declarada en correos (23-11-2026):** Con `onboarding@resend.dev` (sin dominio propio verificado), Resend solo entrega al titular de la cuenta; Gmail envió confirmación y recuperación a Spam.

---

## 34. Conclusiones y recomendaciones

### 34.1. Conclusiones del proyecto

1. **Un `200` en `/api/salud` no garantiza un despliegue sano:** En `INC-2026-001` (`INC-01`), Render mantuvo el código previo tras fallar `config:cache`; la prevención real fue la prueba `DepuracionSentryTest::test_la_configuracion_se_puede_cachear` y el indicador M6.
2. **La integridad referencial del motor protege el negocio:** Las llaves `RESTRICT` impidieron borrar productos con ventas durante el simulacro, y el simulacro con daño real (`CON-01`/`CON-03`) demostró la capacidad de restauración (RTO 0,93 s en local).
3. **Los percentiles y la segmentación reflejan la operación real:** Evaluar `p95` con umbral preventivo/crítico y reducir a la mitad el umbral en mostrador alinea el monitoreo con la atención presencial.

### 34.2. Recomendaciones operativas

| N.º | Recomendación | Cierra / Mitiga |
|---|---|---|
| **R1** | Automatizar en CI la verificación post-despliegue de `/api/catalogo`, `/docs/v1` y `/api/productos/destacados` (M6). | Detección tardía de despliegues fallidos (`INC-2026-001`) |
| **R2** | Programar la ejecución diaria de `infra/backup/backup_postgres.ps1` con copia fuera de sitio en S3/R2 (M9). | Cobertura efectiva de RPO 24 h y regla 3-2-1 |
| **R3** | Migrar archivos subidos (`storage/app`) a almacenamiento de objetos y evaluar plan de pago en Render. | Disco efímero y suspensión cada 15 min (RNF05) |
| **R4** | Verificar un dominio propio en Resend (SPF/DKIM) antes de enviar correos a clientes reales. | Restricción de entrega en entorno de pruebas |
| **R5** | Añadir Pint/PHPStan y ESLint al CI, ejecutar prueba de carga `p95` (RNF03) y activar MFA en producción (RF01). | Brechas parciales en RNF07, RNF03 y RF01 |

### 34.3. Transición hacia SUNAT productiva

Hoy `SUNAT_MODE=simulado`: ningún comprobante tiene efecto tributario. El paso a `beta` y `produccion` en Render usa las variables `SUNAT_MODE`, `SUNAT_BASE_URL` y `SUNAT_TOKEN` hacia el microservicio OSE-Greenter (con `APP_ENV=production` y HTTPS), un Usuario Secundario SOL dedicado y el Certificado Digital Tributario (`.pfx`) almacenados como secretos en dicho microservicio, completando la carga con detalle de líneas e impuestos hasta obtener un CDR aceptado en SUNAT beta.
