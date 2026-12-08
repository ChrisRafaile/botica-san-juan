/**
 * Resuelve las rutas de archivos que sirve la API (Web y Tauri).
 * ---------------------------------------------------------------------------
 * POR QUÉ HACE FALTA
 * La base guarda rutas relativas como `/storage/productos/38530.webp` o
 * `storage/productos/38530.webp`. Puestas tal cual en un `src`, el navegador
 * las resuelve contra el origen de la PÁGINA (`tauri.localhost` en escritorio
 * o `*.vercel.app` en web), no contra el backend de Render — provocando 404 e
 * iconos de imagen rota.
 *
 * Esta utilidad centraliza la resolución contra el origen de la API (con
 * respaldo automático al backend desplegado en Render cuando corre en Tauri o
 * en producción sin `VITE_API_URL` absoluta) y descarta el marcador histórico
 * `images/default_image.png` para activar el respaldo visual sin 404.
 */

export const ORIGEN_API_PRODUCCION = 'https://botica-san-juan-api.onrender.com'

const ESQUEMA_DIRECTO = /^(data:|blob:|\/\/)/i
const URL_HTTP = /^https?:\/\//i
const URL_LOCAL_STORAGE = /^https?:\/\/(?:localhost|127\.0\.0\.1|0\.0\.0\.0)(?::\d+)?\/(storage\/.+)$/i
const MARCADORES_SIN_FOTO = new Set([
  'images/default_image.png',
  'default_image.png',
  'storage/default_image.png',
])

export interface OpcionesResolucionMedia {
  apiUrl?: string
  ubicacion?: Pick<Location, 'protocol' | 'hostname'>
  esProduccion?: boolean
}

/** Detecta si la aplicación corre dentro del WebView de Tauri. */
export function esEntornoTauri(ubicacion?: Pick<Location, 'protocol' | 'hostname'>): boolean {
  const loc = ubicacion ?? (typeof window !== 'undefined' ? window.location : undefined)
  if (loc) {
    const protocolo = (loc.protocol || '').toLowerCase()
    const host = (loc.hostname || '').toLowerCase()
    if (protocolo === 'tauri:' || host === 'tauri.localhost' || host.endsWith('.tauri.localhost')) {
      return true
    }
  }
  if (!ubicacion && typeof window !== 'undefined' && '__TAURI_INTERNALS__' in window) {
    return true
  }
  return false
}

function esHostLocal(hostname: string): boolean {
  return /^(localhost|127\.0\.0\.1|0\.0\.0\.0|\[::1\]|::1)$/i.test(hostname)
}

/**
 * Origen de la API sin el sufijo `/api`.
 *
 * - Si `VITE_API_URL` es absoluta (`https://...`), se usa ese origen.
 * - Si `VITE_API_URL` es relativa (`/api`) o falta, en Tauri o en producción
 *   (o cualquier dominio no local) se usa `ORIGEN_API_PRODUCCION` (Render)
 *   para que `/storage/...` nunca se pida contra `tauri.localhost` ni Vercel.
 * - En desarrollo local (`localhost` con proxy de Vite), devuelve `''` para
 *   aprovechar el proxy `/storage` de `vite.config.ts`.
 */
export function origenDeLaApi(opciones?: OpcionesResolucionMedia): string {
  const base = (
    opciones?.apiUrl ??
    (import.meta.env.VITE_API_URL as string | undefined) ??
    '/api'
  ).trim()

  const sinApi = base.replace(/\/api\/?$/i, '').replace(/\/+$/, '')

  if (URL_HTTP.test(sinApi)) {
    return sinApi
  }

  const loc = opciones?.ubicacion ?? (typeof window !== 'undefined' ? window.location : undefined)
  const esProd = opciones?.esProduccion ?? Boolean(import.meta.env.PROD)

  if (esEntornoTauri(loc) || esProd || (loc?.hostname && !esHostLocal(loc.hostname))) {
    return ORIGEN_API_PRODUCCION
  }

  return sinApi
}

/**
 * Convierte la ruta guardada en la base en una URL que el navegador o Tauri
 * pueda cargar. Devuelve `null` cuando no hay imagen, para que la vista muestre
 * su respaldo limpio en vez de pedir una URL vacía o un 404 conocido.
 */
export function urlDeMedia(
  ruta?: string | null,
  opciones?: OpcionesResolucionMedia,
): string | null {
  const limpia = ruta?.trim()

  if (!limpia) return null
  if (ESQUEMA_DIRECTO.test(limpia)) return limpia

  if (URL_HTTP.test(limpia)) {
    const coincidenciaLocal = limpia.match(URL_LOCAL_STORAGE)
    if (coincidenciaLocal) {
      const origen = origenDeLaApi(opciones)
      if (origen && !/^https?:\/\/(?:localhost|127\.0\.0\.1|0\.0\.0\.0)(?::\d+)?$/i.test(origen)) {
        return `${origen}/${coincidenciaLocal[1]}`
      }
    }
    return limpia
  }

  const relativa = limpia.replace(/^\/+/, '')
  if (MARCADORES_SIN_FOTO.has(relativa.toLowerCase())) return null

  const origen = origenDeLaApi(opciones)
  return origen ? `${origen}/${relativa}` : `/${relativa}`
}

/**
 * Manejador de `@error` para imágenes.
 *
 * Oculta el elemento en lugar de dejar el icono de imagen rota, que es peor que
 * no mostrar nada. Ocurre cuando el archivo existe en la base pero ya no está
 * en el servidor, algo habitual tras una migración de datos.
 *
 * OJO CON EL RESPALDO: tiene que ser un elemento HERMANO que se pinte siempre
 * y quede debajo, no un `v-else`. Un `v-else` es mutuamente excluyente con el
 * `v-if` de la imagen, así que al ocultarse el <img> no aparece nada y queda
 * un hueco vacío. Eso pasó en el catálogo público.
 *
 * Si la vista necesita decidir entre imagen y respaldo, no uses esta función:
 * registra el fallo en el estado del componente y condiciona con él.
 */
export function ocultarSiFalla(evento: Event): void {
  const img = evento.target as HTMLImageElement | null

  if (img) img.style.display = 'none'
}
