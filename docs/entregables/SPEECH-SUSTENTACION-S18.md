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
