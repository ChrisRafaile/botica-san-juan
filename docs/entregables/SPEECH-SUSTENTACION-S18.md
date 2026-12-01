# Guion de Sustentación Final — Botica San Juan (Semana 18)

## 1. Apertura y contexto de cierre (00:00–00:26)

[Compartir pantalla en la portada del informe y desplazar hacia el capítulo XXVI en la pág. {{PAG:XXVI}}.]

Buenas noches. Soy Christopher Rafaile y presento el cierre del Sistema Web de Gestión Farmacéutica, POS Offline y Portal Cliente para la Botica San Juan, versión final v0.9.0. Tras construir, asegurar y desplegar la solución entre APF1 y APF3, este capítulo XXVI demuestra que el sistema ya opera como un servicio de TI monitoreado y recuperable ante fallas reales.

## 2. Correcciones del APF3 y cierre del Scrum Board (00:26–01:05)

[Mostrar pág. {{PAG:26.1}} — cuadro de observaciones O-B1 a O-B4 y O-F1 a O-F3.]

En 26.1 cerramos las cuatro observaciones de contenido pendientes del APF3, de O-B1 a O-B4, y tres ajustes de forma. Re-ejecutamos las suites hasta alcanzar 743 pruebas en verde y 62 migraciones en PostgreSQL 16; homologamos cifras del portal; servimos fotografías reales para 194 productos con respaldo en producción; y unificamos el informe al estado final cerrado.

[Bajar a la pág. {{PAGFIG:S18-06-sprint-board-lista.png}} — {{FIG:S18-06-sprint-board-lista.png}}, tablero en vista de lista.]

El tablero Scrum en lista confirma el cierre de los Sprints 1 al 6, con las doce historias HU01 a HU12 en Hecho y cuatro pendientes declarados como trabajo futuro.

## 3. Monitoreo activo/pasivo, umbrales M1–M12 y prueba de caída (01:05–02:07)

[Mostrar pág. {{PAG:26.2}} (apartado 26.2) y bajar a la pág. {{PAGFIG:S18-08-posthog-anonimo.png}} — {{FIG:S18-08-posthog-anonimo.png}}, PostHog.]

En 26.2 cubrimos monitoreo activo, pasivo, reactivo y proactivo. Sentry alerta excepciones por correo en 27 segundos, y PostHog registra navegación en producción con identificadores anónimos.

[Mostrar pág. {{PAG:26.2.3}} — matriz M1–M12; luego pág. {{PAGFIG:S18-14-betterstack-config.png}} — {{FIG:S18-14-betterstack-config.png}}, configuración de Better Stack: cada 3 min, cuatro regiones y aviso por correo.]

La matriz M1 a M12 define umbrales preventivos, críticos y la acción concreta ante cada alerta, reduciendo a la mitad el umbral del mostrador POS. Better Stack sondea la salud cada tres minutos por fases; como esto evita la suspensión gratuita de Render a los 15 minutos, declaramos el 99 por ciento no verificable en capa gratuita.

[Mostrar pág. {{PAG:26.2.4}} — tabla de hitos y {{FIG:S18-15-monitor-caida-local.png}} (pág. {{PAGFIG:S18-15-monitor-caida-local.png}}).]

Además, en 26.2.4 ejecutamos una prueba controlada de caída sin tocar producción: detuvimos la API local a las 22:11:43 y el monitor emitió la alerta a los 27,3 segundos tras dos fallos seguidos bajo el umbral M1, registrando la recuperación al volver el servicio; un tiempo del mismo orden que la alerta de Sentry de 27 segundos.

## 4. Gestión de eventos de operación (02:07–02:48)

[Mostrar pág. {{PAG:26.3}} (apartado 26.3) y bajar a la pág. {{PAG:26.3.2}} — tabla de eventos.]

En 26.3 documentamos la bitácora persistente con EventoOperacion en tres niveles reales: info, warning y error. Los fallos críticos se registran como error con código estable, escalan por M12 o Sentry, y se consultan en el visor administrativo con enmascaramiento de datos sensibles.

[Bajar a la pág. {{PAGFIG:S18-09-gmail-mosaico.png}} — {{FIG:21-resend-api-logs-200.png}} (Resend) y {{FIG:S18-09-gmail-mosaico.png}} (mosaico de Gmail).]

Al probar el correo transaccional en producción, los cuatro envíos respondieron 200 en Resend. Sin embargo, el mosaico de Gmail muestra la realidad sin maquillar: bienvenida y pedido llegaron a Recibidos, pero confirmación y recuperación cayeron en Spam por usar el remitente compartido sin dominio verificado con SPF y DKIM.

## 5. Gestión de incidentes ITIL 4 (02:48–03:27)

[Mostrar pág. {{PAG:26.4}} — matriz P1–P4, roles y {{FIG:DG-02.png}} (pág. {{PAGFIG:DG-02.png}}).]

En 26.4 aplicamos ITIL 4 con matriz Impacto por Urgencia de P1 a P4, flujo de diez etapas y roles de recepción, atención y cierre.

[Mostrar pág. {{PAG:26.4.2}} — cuadro de incidentes y {{FIG:S18-10-github-incidentes.png}} (pág. {{PAGFIG:S18-10-github-incidentes.png}}).]

Documentamos tres incidentes cerrados en GitHub Issues: el número 83, P1, por un cierre anónimo en Sentry que impedía cachear la configuración en Render, resuelto en 12 minutos; el número 84, P2, por un error 500 en el catálogo; y el número 85, P2, por CORS bloqueando Idempotency-Key en cobros del portal. Cada uno quedó con arreglo en producción y prueba preventiva.

## 6. Continuidad operativa, respaldos y conmutación (03:27–04:42)

[Mostrar pág. {{PAG:26.5}} — BIA y {{FIG:DG-03-rto-rpo.png}} (pág. {{PAGFIG:DG-03-rto-rpo.png}}).]

En 26.5 definimos la continuidad operativa con objetivos de RTO menor o igual a 60 minutos y RPO menor o igual a 24 horas.

[Mostrar {{FIG:S18-12-backup-corrida-ok.png}} (pág. {{PAGFIG:S18-12-backup-corrida-ok.png}}) y {{FIG:CON-04-simulacro-neon.png}} (pág. {{PAGFIG:CON-04-simulacro-neon.png}}).]

En respaldos, la primera corrida real del respaldo diario automático en GitHub Actions terminó en Success en 53 segundos, generando un artefacto cifrado con AES-256 de 57,2 kilobytes y retención de 14 días. Además, ambos simulacros siguieron la secuencia Antes, Pérdida simulada y Después: en CON-01 local borramos 5 filas y recuperamos 5 de 5 con RTO de 0,93 segundos; en CON-04 sobre Neon ejecutamos TRUNCATE en productos y lotes y restauramos por PITR los 884 productos, 886 lotes y 4 509 unidades con MD5 idéntico, RTO de 19,4 segundos y 0 filas perdidas, muy por debajo de los 60 minutos y 24 horas comprometidos.

[Mostrar {{FIG:DG-05-conmutacion.png}} (pág. {{PAGFIG:DG-05-conmutacion.png}}) y {{FIG:S18-13-conmutacion-offline.png}} (pág. {{PAGFIG:S18-13-conmutacion-offline.png}}).]

En 26.5.5, el POS conmuta a modo offline con IndexedDB y cola idempotente por UUID v4: el ensayo validó el corte de red, dos ventas en contingencia, la sincronización con cola en cero y el reenvío sin duplicar comprobantes.

## 7. Resultados finales, conclusiones y cierre (04:42–05:52)

[Mostrar pág. {{PAG:26.6}} — {{FIG:S18-02-app-vercel.png}} (pág. {{PAGFIG:S18-02-app-vercel.png}}) y matriz RF/RNF.]

En 26.6 resumimos la versión v0.9.0: 743 pruebas automatizadas, 62 migraciones, 884 productos, contrato OpenAPI 0.9.0 y trece de quince requerimientos funcionales implementados.

[Desplazar a 26.7.1 (pág. {{PAG:26.7}}), XXVII Conclusiones (pág. {{PAG:XXVII}}), XXVIII Referencias (pág. {{PAG:XXVIII}}) y Anexos A al D (pág. {{PAG:Anexo A}}).]

Cerramos en 26.7.1 con un balance honesto. Qué funcionó: las alertas en 27 segundos en Sentry y 27,3 segundos en el monitor local, los simulacros con RTO de 0,93 y 19,4 segundos sin pérdida de datos, y las 743 pruebas en verde. Qué no funcionó o sigue limitado: Render se suspende a los 15 minutos con unos 50 segundos de arranque en frío, impidiendo verificar el 99 por ciento de disponibilidad; además falta la prueba de carga p95 y Gmail envía correos a Spam sin dominio propio. Qué mejoraríamos: verificar dominio con SPF y DKIM, migrar a un plan sin suspensión, replicar respaldos fuera de los 14 días hacia S3 o R2, activar MFA en producción y completar la transición de SUNAT a beta y producción con OSE-Greenter. Muchas gracias, quedo atento a sus preguntas.

@@APOYO@@

## A. Guía rápida de las herramientas abiertas en Edge

> Regla de oro en todas las pestañas: no abrir ajustes con secretos, tokens ni correos personales; si una vista los muestra, cambiar de pestaña antes de compartir pantalla.

| Herramienta | Qué se muestra en la pestaña | Qué demuestra | Frase clave (15–20 s) |
|---|---|---|---|
| **Better Stack** | Monitor «Botica San Juan API - salud» y la página pública de estado (botica-san-juan.betteruptime.com) | Disponibilidad comprobada desde fuera: `GET /api/salud` cada 3 min desde cuatro regiones, 1 min de confirmación y aviso por correo | «Better Stack consulta la API desde fuera de Render cada tres minutos y desde cuatro regiones; si dos chequeos fallan, abre un incidente y me avisa por correo. La página de estado la puede ver cualquiera sin iniciar sesión.» |
| **Sentry** | Feed de incidencias de `botica-backend` y `botica-frontend`; ajustes *Security & Privacy* | Errores en tiempo real con su traza; alerta por correo a los 27 s; sin datos personales (`send_default_pii` desactivado y filtro propio antes del envío) | «Sentry recibe cada excepción del portal y de la API con su traza; la alerta me llegó por correo a los 27 segundos. No viaja información personal: el SDK no envía IP ni cookies y un filtro propio enmascara el resto antes de salir.» |
| **PostHog** | *Explore events*: vistas de página de `botica-san-juan.vercel.app` | Monitoreo pasivo de la navegación real con identificadores anónimos | «PostHog me dice qué páginas se usan en producción, pero cada visitante es solo un identificador anónimo: no hay nombres ni correos.» |
| **Resend + Gmail** | *Logs* de la API con `POST /emails` en 200; en Gmail, la alerta de Sentry y los correos transaccionales | Que los correos salen y llegan; la limitación del remitente compartido | «Resend aceptó los cuatro envíos con estado 200 y Gmail los recibió; pero con el remitente de pruebas `onboarding@resend.dev` los que llevan enlace caen en Spam. Se corrige verificando un dominio propio con SPF y DKIM.» |
| **Vercel y Render** | Panel de despliegues de cada uno | Arquitectura separada: el frontend Vue se sirve desde la red de borde de Vercel y la API Laravel 12 corre en un contenedor Docker en Render; ambos se despliegan solos desde `main` | «El frontend vive en el borde de Vercel y sigue cargando aunque la API caiga; la API es un contenedor Docker en Render. Cada merge a `main` se despliega solo en los dos.» |
| **Neon Console** | Proyecto `botica-san-juan`, rama `production` | PostgreSQL 16 gestionado con restauración a un punto en el tiempo (PITR) | «La base es PostgreSQL 16 en Neon. Con PITR recuperé el catálogo completo en 19,4 segundos sobre una rama copia, sin tocar producción y con cero filas perdidas.» |
| **GitHub** | Repositorio; Issues filtrados por `label:incidente` (#83–#85); Actions con `CI/CD` y `backup-diario.yml` | Trazabilidad de los tres incidentes cerrados, el pipeline de integración y el respaldo diario cifrado AES-256 | «Los tres incidentes reales están registrados y cerrados con causa, solución y verificación. Actions corre la suite en cada cambio y respalda la base cada día a las 03:00, cifrada; las credenciales son secretos que nadie ve.» |

## B. Demostración en vivo en Vercel (2–3 min)

> Antes de empezar: abrir `https://botica-san-juan-api.onrender.com/api/salud` unos minutos antes para despertar la API (la capa gratuita tarda unos 50 s en el arranque en frío). La demostración solo consulta: no se cobra, no se edita ni se borra nada.

[Paso 1 · Portal público: abrir https://botica-san-juan.vercel.app y escribir «paracetamol» en el buscador.]

Este es el portal público en producción. El catálogo tiene 884 productos reales, 194 de ellos con su fotografía, y la búsqueda responde mientras escribo. Todo esto lo sirve Vercel desde su red de borde.

[Paso 2 · Acceso y roles: Iniciar sesión con la cuenta de demostración de administrador. La contraseña no está en este documento.]

Ahora entro con la cuenta de demostración de administrador. El sistema aplica roles: un cliente solo vería su portal, y el administrador entra al panel de gestión.

[Paso 3 · Operación comercial y FEFO: abrir Punto de venta, buscar un producto y mostrar el desglose; luego Inventario → Alertas. No pulsar Cobrar.]

En el punto de venta la búsqueda es inmediata y el sistema calcula solo el valor de venta, el IGV del 18 % y el total. En Inventario, Alertas reúne los vencimientos próximos y el stock bajo por lote: es el control FEFO, primero se vende lo que vence primero.

[Paso 4 · Observabilidad desde la app: abrir Sistema → Bitácora (/admin/eventos).]

Esta es la bitácora de operación. Cada evento lo escribe el propio código, con su nivel y un código estable, como CORREO_ENVIADO o PEDIDO_CANCELADO. Es de solo inserción: la aplicación los registra y no los modifica.

[Paso 5 · Cierre técnico: abrir en otra pestaña https://botica-san-juan-api.onrender.com/api/salud.]

Para cerrar, la verificación directa: el endpoint de salud responde ok verdadero, base verdadero y cola verdadero, con la versión 0.9.0. La API está viva, conectada a Neon y con su cola de trabajos funcionando. Es exactamente lo que Better Stack comprueba cada tres minutos.
