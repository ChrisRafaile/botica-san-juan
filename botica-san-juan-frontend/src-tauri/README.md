# Boticas San Juan POS · app de escritorio (Tauri 2)

La interfaz es la misma aplicación Vue del portal; Tauri la empaqueta en una
ventana de Windows (WebView2) y añade una sola cosa que el navegador no puede
hacer: **imprimir el ticket directo en la ticketera**, en ESC/POS y modo RAW,
sin diálogo.

## Comandos

```bash
pnpm tauri dev     # Vite en :5173 (modo tauri) + ventana nativa
pnpm tauri build   # instaladores NSIS y MSI en src-tauri/target/release/bundle
cd src-tauri && cargo test   # pruebas del armado ESC/POS (sin impresora)
```

`beforeBuildCommand` llama a Vite con `node node_modules/vite/bin/vite.js` en
lugar de `pnpm build-only`: así no depende de que el gestor de paquetes esté
en el PATH de quien empaqueta (en el equipo de desarrollo `pnpm` global no
arranca). Tampoco repite el `vue-tsc`: la verificación de tipos ya la exige el
build web y la integración continua; aquí solo se genera `dist/`.

## URL de la API

`vite build --mode tauri` carga `../.env.tauri`, que fija
`VITE_API_URL=https://botica-san-juan-api.onrender.com/api`. El build web de
Vercel (modo `production`) no lee ese archivo, así que no cambia.

El origen de la ventana es `http://tauri.localhost`: el backend tiene que
incluirlo en `CORS_ALLOWED_ORIGINS`.

## Seguridad

**Capability `default`** (`capabilities/default.json`): `core:default` y los
dos comandos propios (`listar_impresoras`, `imprimir_ticket_termico`). Sin
plugins: ni sistema de archivos, ni shell, ni HTTP nativo.

**CSP** (`tauri.conf.json`). Orígenes externos permitidos y por qué:

| Directiva     | Origen                                                     | Motivo                                              |
|---------------|------------------------------------------------------------|-----------------------------------------------------|
| `connect-src` | `https://botica-san-juan-api.onrender.com`                 | API REST                                            |
| `connect-src` | `ipc:` · `http://ipc.localhost`                            | canal de Tauri con Rust                             |
| `connect-src` | `data:` · `blob:`                                          | la foto de la cámara se convierte con `fetch(data:)` |
| `img-src`     | API (`/storage/...`)                                       | fotos subidas al backend                            |
| `img-src`     | `https://pub-14cbbe2f2f4c4fc685de0f5e91d3ccf6.r2.dev`      | fotos del catálogo en R2                            |
| `img-src`     | `https://lh3.googleusercontent.com`                        | avatar de quien entra con Google                    |
| `img-src`     | `https://*.tile.openstreetmap.org`                         | mapa de cobertura (Leaflet)                         |
| `style-src`   | `https://fonts.googleapis.com` · `'unsafe-inline'`          | fuente Inter de `index.html`; estilos en línea de Vue/Leaflet |
| `font-src`    | `https://fonts.gstatic.com`                                | archivos de la fuente Inter                         |

`style-src` está en `dangerousDisableAssetCspModification` porque Tauri añade
nonces a las directivas que modifica, y un nonce anula `'unsafe-inline'`.
`script-src` sí lo modifica Tauri (añade el hash del script en línea de
`index.html`).

Fuera a propósito: **Izipay/Lyra** (pago en línea del portal, no del POS),
**Sentry** y **PostHog** (el build de escritorio no define sus claves, así que
no se cargan; si se activan habría que añadir su host de ingesta a
`connect-src`) y el **iframe de Google Maps** de la página de contacto.

## Impresión

Contrato fijo con `src/services/impresionNativa.ts` (`TicketTermico`). El
armado de bytes está en `src/impresion/escpos.rs` (función pura con pruebas):
`ESC @`, página CP850 (`ESC t 2`) con tabla propia para tildes y ñ,
alineación, negrita, doble tamaño, QR nativo `GS ( k` (modelo 2, corrección
M, módulo 6 en 80 mm / 5 en 58 mm) y corte `GS V 66 0`. El envío al spooler
está en `src/impresion/spooler_windows.rs`; en otros sistemas compila un
sustituto que devuelve error.

La ticketera de la botica es una POS-80C con dos colas (`TICKET METRITO`,
`F_ELECT METRITO`) y sin predeterminada para todos los usuarios: conviene
pasar siempre la impresora elegida en Configuración.
