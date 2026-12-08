<div align="center">

<img src="docs/assets/logo.svg" alt="Botica San Juan" width="92" />

# Botica San Juan

### Sistema Web de Gestión y Control para establecimientos farmacéuticos

Modernización de un sistema legacy en Visual FoxPro hacia una arquitectura web
con control de lotes, trazabilidad de vencimientos y facturación electrónica SUNAT.

<br />

![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?style=flat-square&logo=php&logoColor=white)
![Vue](https://img.shields.io/badge/Vue-3.5-4FC08D?style=flat-square&logo=vuedotjs&logoColor=white)
![TypeScript](https://img.shields.io/badge/TypeScript-5.9-3178C6?style=flat-square&logo=typescript&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-16-4169E1?style=flat-square&logo=postgresql&logoColor=white)
![Tauri](https://img.shields.io/badge/Tauri-2-24C8DB?style=flat-square&logo=tauri&logoColor=white)
![Tests](https://img.shields.io/badge/tests-1041%20passing-22C55E?style=flat-square)
![Versión](https://img.shields.io/badge/versión-1.0.7-0F766E?style=flat-square)

</div>

---

<img src="docs/assets/icons/target.svg" width="18" align="top" />  **El problema**

La Botica San Juan operaba con dos herramientas que no se comunicaban entre sí:
un sistema de gestión en Visual FoxPro, sin soporte oficial desde 2015, y el
Sistema Facturador SUNAT como aplicativo independiente. Cada comprobante se
digitaba dos veces y la carga a la SUNAT acumulaba hasta **catorce días de retraso**.

A eso se sumaba un inventario poco confiable: el registro de lote y fecha de
vencimiento era opcional, y el stock por tienda figuraba en cero en el maestro
de artículos.

<br />

<img src="docs/assets/icons/package.svg" width="18" align="top" />  **Qué hace este sistema**

| | Módulo | Descripción |
|:---:|---|---|
| <img src="docs/assets/icons/shield.svg" width="16" /> | **Seguridad** | Autenticación con tokens, roles diferenciados, segundo factor TOTP y auditoría de cambios críticos |
| <img src="docs/assets/icons/pill.svg" width="16" /> | **Catálogo** | 1 221 productos reales importados del sistema anterior (SYSVGES), con laboratorio, principio activo, código de barras, código DIGEMID y carga masiva desde CSV o Excel |
| <img src="docs/assets/icons/boxes.svg" width="16" /> | **Inventario** | Control de lotes con lógica FEFO y alertas de vencimiento a 90, 60 y 30 días |
| <img src="docs/assets/icons/scan-barcode.svg" width="16" /> | **Punto de venta** | Búsqueda por nombre o principio activo, lectura de código de barras con lector USB o con la cámara, venta por unidad, blíster o caja, cobro mixto y modo sin conexión |
| <img src="docs/assets/icons/receipt.svg" width="16" /> | **Facturación** | Boletas y facturas electrónicas firmadas y enviadas a la SUNAT (entorno beta) por un microservicio aparte, con CDR guardado |
| <img src="docs/assets/icons/receipt.svg" width="16" /> | **Ticket térmico** | Ticket de venta y cierre de caja en 80 o 58 mm: ESC/POS directo a la ticketera desde la app de escritorio, y HTML con `window.print()` en el navegador o como respaldo si la ticketera no está |
| <img src="docs/assets/icons/boxes.svg" width="16" /> | **Caja** | Apertura, movimientos, arqueo y cierre de turno con ticket de cierre (rango de comprobantes, IGV y cobro por medio de pago) |
| <img src="docs/assets/icons/truck.svg" width="16" /> | **Abastecimiento** | Proveedores, órdenes de compra y conciliación con el catálogo DIGEMID |
| <img src="docs/assets/icons/chart-line.svg" width="16" /> | **Reportes** | Tablero de indicadores en tiempo real y exportación a CSV |

<br />

<img src="docs/assets/icons/layers.svg" width="18" align="top" />  **Arquitectura**

Arquitectura en capas con API REST sin estado. El desacople entre Frontend y
Backend permite que la misma API atienda al navegador, a la aplicación de
escritorio (Tauri 2, v1.0.7) y al portal público del cliente. La firma y el
envío a la SUNAT viven en un microservicio propio que custodia el certificado.

```
Presentación     Vue 3 · TypeScript · Pinia · Tailwind CSS
                 App de escritorio Tauri 2 (Rust): impresión ESC/POS 80/58 mm
     │
Aplicación       38 controladores REST · 136 rutas · middleware de rol, CORS y auditoría
     │
Dominio          Ventas · Inventario FEFO · Caja · Compras · Facturación · SunatClient
     │                                                        │
Persistencia     Eloquent · 68 migraciones · PostgreSQL 16     │ HTTPS + token
     │                                                        ▼
Integración      servicio-sunat (PHP + Greenter): XML UBL 2.1, firma, envío y CDR
     │
Infraestructura  Vercel · Render · Neon · HTTPS · health checks · respaldos
```

<br />

<img src="docs/assets/icons/folder-tree.svg" width="18" align="top" />  **Estructura del repositorio**

```
botica_san_juan/
├── botica-san-juan-backend/     API REST en Laravel 12
│   ├── app/Http/Controllers/    38 controladores
│   ├── app/Http/Middleware/     Rol · CORS · auditoría · cabeceras de seguridad
│   ├── app/Services/            Ventas, inventario, caja, facturación, representación impresa
│   ├── app/Console/Commands/    26 comandos (importación y comparación con SYSVGES, SUNAT…)
│   ├── database/migrations/     68 migraciones versionadas
│   └── tests/                   672 pruebas (71 archivos)
├── botica-san-juan-frontend/    SPA en Vue 3 + TypeScript
│   ├── src/
│   │   ├── admin/               Panel administrativo (16 vistas)
│   │   ├── auth/                Autenticación
│   │   ├── client/              Portal público
│   │   └── services/            Cliente HTTP, puente de impresión nativa
│   └── src-tauri/               App de escritorio Tauri 2 (Rust, ESC/POS)
├── servicio-sunat/              Microservicio de firma y envío a la SUNAT (Greenter)
├── infra/                       Infraestructura como código
│   ├── backup/                  Respaldo y restauración de PostgreSQL
│   ├── migracion/               Migración de SQLite a PostgreSQL
│   ├── monitoring/              Health checks e incidentes
│   └── evidencias/              Capturas del sistema en ejecución
├── docs/                        Documentación técnica y operativa
├── scripts/                     Utilitarios de arranque del entorno local
└── legacy-php/                  Versión anterior del sitio, conservada como referencia
```

<br />

<img src="docs/assets/icons/rocket.svg" width="18" align="top" />  **Puesta en marcha**

**Requisitos:** PHP 8.4 con `pdo_pgsql` (y `soap` para `servicio-sunat`), Composer, Node 22.12 o superior, pnpm 12.4.2 y PostgreSQL 16. Para compilar la app de escritorio: Rust estable y las herramientas de compilación de Windows.

```bash
# 1. Base de datos
psql -U postgres -c "CREATE DATABASE botica_san_juan ENCODING 'UTF8';"

# 2. Backend
cd botica-san-juan-backend
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --force
php artisan serve --port=8083

# 3. Frontend
cd ../botica-san-juan-frontend
pnpm install
cp .env.example .env
pnpm dev

# 4. (Opcional) App de escritorio e instalador NSIS
pnpm tauri build --bundles nsis
```

El sistema queda disponible en `http://localhost:5173` y la API en `http://localhost:8083/api`.
El instalador queda en `src-tauri/target/release/bundle/nsis/Boticas San Juan POS_1.0.1_x64-setup.exe`.

<br />

<img src="docs/assets/icons/flask.svg" width="18" align="top" />  **Pruebas**

| Suite | Comando | Resultado al 6/12/2026 |
|---|---|---|
| Backend (PHPUnit, PostgreSQL) | `cd botica-san-juan-backend && php artisan test` | 672 pruebas |
| Frontend (Vitest) | `cd botica-san-juan-frontend && pnpm vitest run` | 320 pruebas en 54 archivos |
| Tipos | `pnpm vue-tsc --build --force` | Sin errores |
| App de escritorio (Rust) | `cd src-tauri && cargo test` | 12 pruebas |
| `servicio-sunat` | `cd servicio-sunat && vendor/bin/phpunit` | 37 pruebas |

Las pruebas cubren autenticación y MFA, autorización por rol, catálogo,
ventas de mostrador con lotes FEFO, caja y cierre, facturación y envío a la
SUNAT, ticket térmico (ESC/POS y HTML), escaneo de códigos de barras,
importación y comparación con SYSVGES, salud y cabeceras de seguridad.

<br />

<img src="docs/assets/icons/git-branch.svg" width="18" align="top" />  **Flujo de trabajo**

El proyecto se gestiona con Scrum en Sprints de dos semanas. El código sigue un
flujo Git simplificado:

| Rama | Propósito |
|---|---|
| `main` | Versión estable desplegada, etiquetada por release |
| `develop` | Integración continua del desarrollo |
| `feature/hu-XX-descripcion` | Una rama por historia de usuario |
| `hotfix/descripcion` | Corrección urgente sobre producción |

Cada push a `main` ejecuta `.github/workflows/release.yml`: lee la versión de
`src-tauri/tauri.conf.json` y, si su tag `v<versión>` o su Release no existen,
los crea con notas generadas. Para publicar una versión basta con subirla en
`tauri.conf.json` y `package.json`.

Los mensajes de commit siguen la convención
[Conventional Commits](https://www.conventionalcommits.org/es/):
`feat`, `fix`, `refactor`, `test`, `docs`, `chore` y `perf`.

<br />

<img src="docs/assets/icons/book.svg" width="18" align="top" />  **Documentación**

| Documento | Contenido |
|---|---|
| [`MANUAL_USUARIO.md`](MANUAL_USUARIO.md) | Manual para el dueño y el personal de mostrador: caja, ventas, inventario, SUNAT y reportes para el contador. Versión para abrir e imprimir: [`docs/MANUAL_USUARIO.html`](docs/MANUAL_USUARIO.html) y [PDF](docs/Manual_Usuario_Botica_San_Juan.pdf) (se regeneran con `python scripts/generar-manual.py`) |
| [`AUDITORIA_Y_PLAN.md`](AUDITORIA_Y_PLAN.md) | Auditoría técnica de agosto y estado actual de cada hallazgo |
| [`DESPLIEGUE.md`](DESPLIEGUE.md) | Arquitectura desplegada, variables de entorno e instalador de escritorio |
| [`FACTURACION-SUNAT.md`](docs/FACTURACION-SUNAT.md) | Facturación electrónica: estado y pasos para producción |
| [`CAMBIOS_BLOQUE1.md`](docs/CAMBIOS_BLOQUE1.md) | Registro de cambios del bloque de fundamentos |
| [`infra/migracion/GUIA_MIGRACION_POSTGRESQL.md`](infra/migracion/GUIA_MIGRACION_POSTGRESQL.md) | Migración de SQLite a PostgreSQL paso a paso |
| [`GO_LIVE_CHECKLIST.md`](docs/GO_LIVE_CHECKLIST.md) | Verificación previa a producción |
| [`CONTINUIDAD_OPERATIVA.md`](docs/CONTINUIDAD_OPERATIVA.md) | Política de continuidad y recuperación |
| [`DEPLOYMENT.md`](docs/DEPLOYMENT.md) | Guía de despliegue |
| [`EVALUACION_PNPM.md`](docs/EVALUACION_PNPM.md) | Evaluación del gestor de dependencias y plan de migración |

<br />

<img src="docs/assets/icons/circle-check.svg" width="18" align="top" />  **Estado del proyecto**

| Componente | Estado |
|---|:---:|
| v1.0.7 desplegada: Vercel (front), Render (API y `servicio-sunat`) y Neon (PostgreSQL 16) | Operativa |
| Fotos de producto estandarizadas (WebP 600×600 sobre blanco, «Quitar fondo»), foto desde el escáner y sugerencia de nombre y marca por código de barras | Operativa |
| Campanita de notificaciones (pedidos web, recetas, SUNAT, stock y caja para el personal; estado del pedido, receta y comprobante para el cliente), corrección de monto inicial y anulación de apertura de caja, escáner con consenso de 3 lecturas, Asistente operativo en vivo e indicador En línea / Sin conexión | Operativa desde v1.0.3 |
| Catálogo real de SYSVGES: 1 221 productos, 121 proveedores, 76 309 unidades en 1 134 lotes activos | Operativa en Neon |
| API REST con 38 controladores, 136 rutas y 68 migraciones | Operativa |
| Seguridad: roles, doble factor, auditoría y cambio de contraseña desde Mi Perfil | Operativa |
| Panel administrativo con 16 vistas | Operativa |
| Punto de venta con lotes FEFO, lector de códigos y cámara | Operativa |
| App de escritorio Tauri 2 (v1.0.7) con impresión ESC/POS 80/58 mm y respaldo HTML | Operativa; instalador NSIS |
| Integración con la SUNAT | Beta: boletas firmadas y aceptadas por la SUNAT beta (CDR código 0). Producción pendiente del certificado digital real |
| Registro de ventas para el contador desde `comprobantes_electronicos` (tipo 01/03/07/08, serie, número, DNI/RUC, base gravada, exonerado, inafecto, IGV, total, estado SUNAT) en Excel y CSV, y paquete contable ZIP del mes con XML firmados y CDR | Operativa desde v1.0.4 |
| Nota de venta en el POS (NV01-0000001): descuenta stock FEFO y suma a la caja, sin SUNAT; ticket térmico sin QR y encabezado igual a SYSVGES | Operativa desde v1.0.5 |
| Ajuste de stock desde Inventario por lotes, con motivo y movimiento por lote; afectación IGV editable en la ficha del producto | Operativa desde v1.0.5 |
| Compras como factura del proveedor: cabecera (factura, guía, condición de pago, con o sin IGV), ítems con cajas × unidades, lote, vencimiento, descuento y precio de venta; al recibir entran al inventario por lote | Operativa desde v1.0.6 |
| Listado de compras paginado en el servidor (10/25/50) con filtros por proveedor, estado, fechas y documento; detalle de las compras históricas de SYSVGES por sus lotes | Operativa desde v1.0.6 |
| Lote y vencimiento inicial al crear un producto con stock (`LOTE-INICIAL` por defecto) | Operativa desde v1.0.6 |
| Visor de lotes y Kardex por producto en Inventario (hora de Lima `-05:00`), buscador y paginación en Alertas de vencimiento, filtros/paginación en Proveedores, Comprobantes y Envíos SUNAT, y corrección de carga de fotos en web y Tauri | Operativa desde v1.0.7 |
| Corte final con SYSVGES | Pendiente: `legado:comparar-sysvfarm` listo; falta una lectura en vivo de la PC de la botica |

<br />

---

<div align="center">

**Proyecto académico** · Curso Integrador II: Sistemas
Universidad Tecnológica del Perú · Christopher Lincoln Rafaile Naupay

Iconografía de [Lucide](https://lucide.dev), bajo licencia ISC.

</div>
