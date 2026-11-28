# Procedimiento de capturas en vivo y diagramas — Semana 18 (Proyecto Final)

- **Fecha y hora de ejecución:** 2026-11-28, entre 17:33 y 17:50 (America/Lima, UTC-05:00)
- **Navegador utilizado:** Microsoft Edge (`channel: 'msedge'` vía Playwright sobre `infra/evidencias/node_modules/playwright`, tema claro, sin pestañas ni barra de tareas)
- **Verificación previa de la API:** `Invoke-WebRequest https://botica-san-juan-api.onrender.com/api/salud` → `HTTP 200` (`{"ok":true,"base":true,"cola":true,"version":"0.9.0","hora":"2026-11-28T22:33:22+00:00"}`)

---

## 1. Capturas en vivo generadas

| Archivo | Fecha y hora (UTC-05) | URL exacta | Dimensiones | Censura aplicada | Estado |
|---|---|---|---|---|---|
| `S18-01-scrum-board.png` | 2026-11-28 ≈18:03 (recaptura tras mover las tarjetas) | `https://github.com/users/ChrisRafaile/projects/1/views/1?layout=board` | `1810×640 px` (franja superior) | Ninguna requerida (vista pública sin sesión: sin cuentas, correos ni tokens) | Generada |
| `S18-02-app-vercel.png` | 2026-11-28 17:44 | `https://botica-san-juan.vercel.app/products` | `1600×1000 px` | Ninguna requerida (catálogo público de 884 productos, sin sesión ni datos personales) | Generada |
| `S18-04-betterstack.png` | 2026-11-28 17:44 | `https://botica-san-juan.betteruptime.com/` | `1600×1000 px` | Ninguna requerida (página pública de estado del servicio, sin correos ni credenciales) | Generada |

### Capturas omitidas por requerir inicio de sesión

Conforme a la regla de no ingresar credenciales ni buscarlas en `.env`, no se generaron los archivos de pantallas protegidas al comprobar que redirigían a inicio de sesión sin sesión accesible en la instancia de Edge ejecutada:

| Archivo omitido | URL consultada | Redirección observada | Evidencia previa de referencia en el repositorio |
|---|---|---|---|
| `S18-03-admin-eventos.png` | `https://botica-san-juan.vercel.app/admin/eventos` | `https://botica-san-juan.vercel.app/login` | `15-admin-eventos-resend-ok.png`, `EF-02-bitacora.png` |
| `S18-05-sentry.png` | `https://sentry.io/issues/` | `https://sentry.io/auth/login/` | `25-sentry-observabilidad-prod.png`, `28-sentry-alerta-correo-prod.png` |

---

## 2. Cómo reproducir cada captura

### `S18-01-scrum-board.png`
Estado capturado: HU01 a HU12 y las issues #73 a #77 en `Hecho` (17), y en `Product Backlog`
solo los cuatro pendientes cerrados como no planificados (#78 a #81, trabajo futuro).

1. Abrir Chrome sin sesión (headless con playwright-core) con viewport `1860×1250`.
2. Navegar a `https://github.com/users/ChrisRafaile/projects/1/views/1?layout=board`.
3. Esperar a `networkidle` + 2,5 s para que se dibujen las 5 columnas (`Product Backlog`, `Sprint Backlog`, `En progreso`, `En revision`, `Hecho`).
4. Capturar desde `y = 70` (bajo la barra de GitHub) y recortar a la franja superior de 1810×640 px: muestra los cinco contadores y se lee al ancho de la página del informe.

### `S18-02-app-vercel.png`
1. Despertar la API si está en frío: `Invoke-WebRequest https://botica-san-juan-api.onrender.com/api/salud`.
2. Abrir Microsoft Edge con viewport `1600×1000` en tema claro.
3. Navegar a `https://botica-san-juan.vercel.app/products`.
4. Esperar a `networkidle` + 3 s hasta verificar que carguen las tarjetas con fotografías reales y el contador `Mostrando 1–24 de 884 productos`.
5. Capturar la ventana (`fullPage: false`).

### `S18-04-betterstack.png`
1. Abrir Microsoft Edge con viewport `1600×1000` en tema claro.
2. Navegar a `https://botica-san-juan.betteruptime.com/`.
3. Esperar a `networkidle` + 3 s hasta que se muestre el estado `All services are online` y la barra de `Botica San Juan API - salud` (`Operational`, `100% uptime`).
4. Capturar la ventana (`fullPage: false`).

### Reproducción manual de `S18-03-admin-eventos.png` y `S18-05-sentry.png` (requiere sesión iniciada)
- **`S18-03-admin-eventos.png`:** Iniciar sesión como administrador en `https://botica-san-juan.vercel.app/login` en una ventana nueva de Edge (`1600×1000`), navegar a `/admin/eventos`, esperar la carga de eventos `INFO`, `WARNING` y `ERROR`, capturar la ventana sin pestañas ni barra de tareas y censurar con rectángulos opacos cualquier correo o identificador personal visible.
- **`S18-05-sentry.png`:** Iniciar sesión en `https://sentry.io` en una ventana nueva de Edge (`1600×1000`), abrir la vista *Issues* de los proyectos `botica-backend` / `botica-frontend`, capturar sin pestañas ni barra de tareas y censurar con rectángulos opacos cualquier correo de cuenta o dato de organización personal.

---

## 3. Diagramas generados con `archify`

Ambos diagramas fueron validados con `archify finalize` (`validate`, `deliver`, `check` y `browser-check` en verde) y renderizados en **tema claro** a `1920 px` de ancho para impresión en blanco y negro:

| Archivo | Tipo Archify | Dimensiones | Fuente Archify (`.archify/`) | Censura aplicada |
|---|---|---|---|---|
| `DG-03-rto-rpo.png` | `timeline` | `1920×1282 px` | `.archify/timeline-rto-rpo-20261128-173700/candidate.json` | Ninguna requerida (datos técnicos e ilustrativos sin PII) |
| `DG-04-arquitectura-operacion.png` | `architecture` | `1920×1359 px` | `.archify/architecture-operacion-drp-20261128-173700/candidate.json` | Ninguna requerida (arquitectura sin logotipos ni credenciales) |
