# Despliegue a producción · v1.0.5

Arquitectura del entorno desplegado, procedimiento y decisiones. Actualizado
al 7 de diciembre de 2026 (commit en `main`, etiqueta `v1.0.5`). Fue también
la evidencia del punto 20 de la guía del APF2.

---

## 1. Arquitectura

| Capa | Servicio | Por qué |
|---|---|---|
| Base de datos | Neon · PostgreSQL 16 gestionado | Mismo motor que en desarrollo. Reanuda solo tras inactividad, así que un enlace revisado semanas después sigue respondiendo. Copias de seguridad y restauración a un punto en el tiempo incluidas. |
| API | Render · contenedor Docker | Laravel necesita un proceso persistente: colas, comandos programados y conexiones de base reutilizadas. Un entorno sin servidor obligaría a rediseñar esas tres cosas. |
| Front-End | Vercel · sitio estático | El build de Vite produce archivos estáticos. Una red de distribución los sirve desde el nodo más cercano, que es lo que corresponde. |
| Firma SUNAT | Render · `botica-san-juan-sunat` (PHP + Greenter) | Custodia el certificado y la clave SOL fuera de la API. La API le envía cada comprobante por HTTPS con un token. |
| Caja | App de escritorio Tauri 2 · instalador NSIS | La misma SPA dentro de WebView2, más un módulo en Rust que manda el ticket en ESC/POS a la cola de Windows, sin diálogo. |

Separar API y Front-End en dos proveedores no es un capricho: tienen
necesidades opuestas. El Front-End quiere estar replicado y cerca del usuario;
la API quiere estar cerca de la base de datos y no replicarse.

---

## 2. Estado actual

| Componente | Estado | Comprobación |
|---|---|---|
| Base de datos | **Operativa** | Neon · 1 225 productos (catálogo SYSVGES sincronizado el 7-dic), 1 263 lotes con stock, 77 591 unidades, 121 proveedores, 68 migraciones |
| API | **Desplegada** | `GET /api/salud` → `{"ok":true,"base":true}` en botica-san-juan-api.onrender.com; despliegue automático desde `main` |
| Firma SUNAT | **Desplegada · beta** | `GET https://botica-san-juan-sunat.onrender.com/salud` → `{"ok":true,"ambiente":"beta"}`; B001-12 a B001-15 aceptadas con CDR código 0 |
| Front-End | **Desplegado** | botica-san-juan.vercel.app responde 200 sin exigir autenticación |
| App de escritorio | **v1.0.5** | `Boticas San Juan POS_1.0.5_x64-setup.exe` (NSIS), instalada en la laptop de desarrollo y en la PC de caja (`raul07`) |
| Control de acceso | **Verificado** | `/api/productos` → 200; `/api/tablero`, `/api/pedidos` y `/api/caja/{id}/cierre` → 401 sin token |

### Cuatro fallos que solo aparecieron al desplegar

Ninguno daba síntoma en desarrollo. Se dejan anotados porque el mensaje de
error no apuntaba a la causa en ninguno de los cuatro casos.

| # | Síntoma | Causa real |
|---|---|---|
| 1 | `composer: not found` al construir | La imagen `dunglas/frankenphp` no trae Composer. Se copia el binario de la imagen oficial. |
| 2 | «Falta la configuración de base de datos» con la base bien puesta | El arranque exigía `DB_HOST`, pero `config/database.php` lee `DB_URL`, que es la que declara el blueprint. |
| 3 | `View path not found` al cachear vistas | `storage/framework/views` no existe: su contenido está en `.gitignore` **y** en `.dockerignore`. Hay que crearlo con `mkdir -p`. |
| 4 | `frankenphp: Operation not permitted` | El binario trae `CAP_NET_BIND_SERVICE` y Render no ejecuta binarios con capacidades. Aquí sobra: escucha en un puerto alto. Se retira con `setcap -r`. |

El primero se encontró reproduciendo la construcción en local con
`docker build`, que dio el error exacto en segundos en lugar de esperar al
panel. Los otros tres, leyendo el registro de despliegue.

---

## 3. Qué datos se llevaron a producción y cuáles no

| Tabla | ¿Se copia? | Motivo |
|---|---|---|
| `categorias`, `subcategorias`, `productos`, `lotes` | Sí | No identifican a nadie. Son lo que hace representativa la demostración. |
| `usuarios` | **No** | Nombre, DNI, correo y teléfono reales de cinco personas. |
| `pedidos`, `pedido_detalles`, `pedido_pagos` | **No** | Contienen nombre y documento de clientes. |
| `comprobantes_electronicos` | **No** | Llevan el RUC del contribuyente. |

El entorno desplegado es una URL pública que se entrega como evidencia
académica. Publicar ahí datos personales de terceros para ilustrar un trabajo
de curso no es aceptable, aunque técnicamente fuera trivial.

En su lugar, `UsuariosDemostracionSeeder` crea dos cuentas ficticias cuyas
contraseñas llegan por variables de entorno y no viven en el repositorio.

---

## 4. Variables de entorno de la API

| Variable | Valor | Nota |
|---|---|---|
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | Con `true`, una excepción devuelve al navegador la traza completa y el contenido del entorno. |
| `APP_KEY` | `base64:…` | `php artisan key:generate --show` |
| `APP_URL` | URL pública de la API | |
| `DB_CONNECTION` | `pgsql` | |
| `DB_URL` | Cadena del endpoint **directo** de Neon | Ver el apartado 6. Es la que lee `config/database.php`. |
| `DB_SSLMODE` | `require` | Neon rechaza conexiones sin cifrar. |
| `CORS_ALLOWED_ORIGINS` | `https://botica-san-juan.vercel.app,http://tauri.localhost` | Sin `*`: el navegador rechaza el comodín junto con credenciales. `http://tauri.localhost` es el origen de la app de escritorio. |
| `SUNAT_MODE` | `beta` (hoy) · `produccion` | `simulado` no sale del proceso. |
| `SUNAT_BASE_URL` | URL HTTPS de `botica-san-juan-sunat` | Nunca la de la SUNAT: el backend lo rechaza (CFG03). |
| `SUNAT_TOKEN` | Igual a `SERVICE_TOKEN` del microservicio | |
| `SESSION_DRIVER` | `array` | La API autentica con tokens; no hay sesiones de navegador que guardar. |
| `LOG_CHANNEL` | `stderr` | En un contenedor los registros van a la salida estándar, no a un archivo que se pierde al reiniciar. |

---

## 5. Procedimiento

### 5.1. API en Render

1. En Render, **New → Blueprint** sobre `ChrisRafaile/botica-san-juan`: el
   `render.yaml` declara `botica-san-juan-api` (`rootDir:
   botica-san-juan-backend`, Docker) y `botica-san-juan-sunat`.
2. Completar las variables de la tabla anterior en `botica-san-juan-api`.
3. Cada push a `main` despliega solo. El `entrypoint` corre
   `php artisan migrate --force` antes de escuchar.

Comprobación:

```
GET https://<api>/api/salud   →  {"ok":true,"base":true,"hora":"…"}
```

### 5.2. Front-End en Vercel

1. Instalar la aplicación de GitHub de Vercel en el repositorio.
2. Importar el repositorio con *Root Directory* `botica-san-juan-frontend`.
3. Variable `VITE_API_URL` = `https://<api>/api`.
4. Desplegar.

`VITE_API_URL` se incrusta en el momento de compilar, no se lee en ejecución:
cambiarla exige volver a compilar. Es la diferencia entre una variable de
build y una de tiempo de ejecución, y confundirlas produce un front que apunta
a la API equivocada sin ningún error visible.

### 5.3. Microservicio SUNAT (`botica-san-juan-sunat`) en Render

El envío a SUNAT corre en un servicio separado (`servicio-sunat/`) que aísla el certificado digital (`.p12`/`.pfx`) y la clave SOL respecto de la API principal:

1. En Render, el blueprint (`render.yaml`) propone automáticamente el segundo servicio **`botica-san-juan-sunat`** (`rootDir: servicio-sunat`, `healthCheckPath: /salud`).
2. Como el contenedor tiene disco efímero, el certificado se carga mediante la variable **`SUNAT_CERT_BASE64`** (en lugar de subir el `.p12` al repositorio). Para convertir un `.p12`/`.pfx` a Base64 en una sola línea:
   - **PowerShell:** `[Convert]::ToBase64String([IO.File]::ReadAllBytes("ruta\certificado.p12")) | Set-Clipboard`
   - **Linux / macOS:** `base64 -w 0 certificado.p12`
3. Completar en `botica-san-juan-sunat` las variables `SUNAT_ENV`, `SERVICE_TOKEN`, `SUNAT_CERT_BASE64`, `SUNAT_CERT_CLAVE`, `SUNAT_SOL_USUARIO`, `SUNAT_SOL_CLAVE` y `COMPANY_*`.
4. En **`botica-san-juan-api`**, configurar `SUNAT_MODE` (`beta` o `produccion`), `SUNAT_BASE_URL` (URL HTTPS de `botica-san-juan-sunat`) y `SUNAT_TOKEN` (idéntico a `SERVICE_TOKEN`).
5. Comprobación: `GET https://<sunat-service>/salud` → `{"ok":true,"ambiente":"..."}`.

**Para pasar de beta a producción** (pendiente al 6/12/2026):

| Dónde | Variable | Valor de producción |
|---|---|---|
| `botica-san-juan-sunat` | `SUNAT_ENV` | `produccion` |
| | `COMPANY_RUC` | `10075148297`; si no coincide con el RUC que envía la API, no se firma |
| | `SUNAT_CERT_BASE64` · `SUNAT_CERT_CLAVE` | Certificado digital real del RUC y su clave. **Bloqueante:** la clave del `certificado2025.p12` no se encontró; recuperarla con la entidad emisora o reemitir |
| | `SUNAT_SOL_USUARIO` · `SUNAT_SOL_CLAVE` | Usuario SOL secundario (`BOTICASJ`, ya en el `.env` local del backend, que Git ignora) |
| `botica-san-juan-api` | `SUNAT_MODE` | `produccion` (exige `APP_ENV=production`, CFG05) |

### 5.4. App de escritorio (caja)

1. En `botica-san-juan-frontend`: `pnpm tauri build --bundles nsis` (pnpm
   12.4.2, Rust estable).
2. Instalador: `src-tauri/target/release/bundle/nsis/Boticas San Juan POS_1.0.1_x64-setup.exe`.
   Se instala sin preguntas con `/S`, en `%LOCALAPPDATA%\Boticas San Juan POS`.
3. En **Configuración** del panel, elegir la cola térmica (`F_ELECT METRITO`
   por defecto) y el ancho (80 o 58 mm). En la PC de la botica, las colas
   `F_ELECT METRITO` y `TICKET METRITO` comparten la POS-80C en `USB001`.
4. Si la cola configurada no existe en el equipo, la app avisa «Impresora
   '…' no encontrada en este equipo» y abre la vista de impresión HTML como
   respaldo (previsualizar o guardar en PDF).

### 5.5. Cerrar el círculo

Con la URL del Front-End ya conocida, actualizar `CORS_ALLOWED_ORIGINS` en la
API. Hasta ese momento el navegador bloquea cada respuesta, aunque la API
responda correctamente a `curl`.

---

## 6. Decisiones que costaron un fallo

**El endpoint de Neon tiene que ser el directo, no el `-pooler`.**
El agrupador de conexiones es PgBouncer en modo transacción, que no conserva
las sentencias preparadas entre consultas. PDO las usa siempre, así que la
primera migración fallaba con `SQLSTATE[25P02]: current transaction is
aborted` —un mensaje que señala a la sentencia siguiente, no a la que falló.

**El arranque falla a propósito si falta `APP_KEY`.**
Sin esa comprobación, Laravel arranca y responde 500 en la primera petición
con un error que no menciona la clave.

**Las migraciones se aplican antes de escuchar.**
Si una falla, el contenedor muere y el despliegue se marca como fallido.
Atender peticiones contra un esquema a medio aplicar es peor que estar caído:
el error aparece más tarde y en forma de datos incorrectos.
