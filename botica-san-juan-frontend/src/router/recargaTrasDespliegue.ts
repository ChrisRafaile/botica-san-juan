/**
 * Recarga única cuando falla la carga de una pantalla tras un despliegue.
 * ---------------------------------------------------------------------------
 * QUÉ PASABA (BOTICA-FRONTEND-2 en Sentry)
 *
 * Cada pantalla se descarga aparte (`() => import('...View.vue')`) y el
 * archivo lleva un hash en el nombre: `LogoutView-BPvJ8pjq.js`. Al publicar
 * una versión nueva en Vercel, esos archivos cambian de nombre y los viejos
 * dejan de existir en el dominio de producción. Una pestaña abierta desde
 * antes sigue pidiendo los nombres viejos, y al navegar el navegador responde
 * «Failed to fetch dynamically imported module»: la pantalla no abre.
 *
 * QUÉ SE HACE
 *
 * Se recarga la página una sola vez hacia la ruta que se quería abrir, y así
 * llega el `index.html` nuevo con los nombres nuevos. La marca en
 * `sessionStorage` impide un bucle: si la recarga anterior fue hace menos de
 * 30 segundos y vuelve a fallar, el problema es otro y se deja ver el error.
 */

const CLAVE = 'botica:recarga-tras-despliegue'
const ESPERA_MS = 30_000

const PATRONES = [
  /Failed to fetch dynamically imported module/i,
  /error loading dynamically imported module/i,
  /Importing a module script failed/i,
  /Unable to preload CSS/i,
  /Loading (?:CSS )?chunk [\w-]+ failed/i,
]

/** ¿Es el error típico de un archivo de pantalla que ya no existe? */
export function esErrorDeCargaDePantalla(error: unknown): boolean {
  const mensaje =
    error instanceof Error ? error.message : typeof error === 'string' ? error : ''

  return PATRONES.some((patron) => patron.test(mensaje))
}

interface Entorno {
  ahora: () => number
  almacen: Pick<Storage, 'getItem' | 'setItem'> | null
  ir: (destino: string) => void
  recargar: () => void
}

function entornoDelNavegador(): Entorno {
  let almacen: Entorno['almacen'] = null
  try {
    almacen = window.sessionStorage
  } catch {
    /* Navegación privada estricta: sin almacén no hay protección contra el
       bucle, así que no se recarga. */
  }

  return {
    ahora: () => Date.now(),
    almacen,
    ir: (destino) => window.location.assign(destino),
    recargar: () => window.location.reload(),
  }
}

/**
 * Recarga una vez. Devuelve `true` si recargó y `false` si ya lo había hecho
 * hace poco (o no puede recordarlo), para que el error siga su curso.
 */
export function recargarUnaVez(destino?: string, entorno: Entorno = entornoDelNavegador()): boolean {
  const { almacen } = entorno
  if (almacen === null) return false

  const anterior = Number(almacen.getItem(CLAVE) ?? 0)
  if (anterior > 0 && entorno.ahora() - anterior < ESPERA_MS) return false

  try {
    almacen.setItem(CLAVE, String(entorno.ahora()))
  } catch {
    return false
  }

  if (destino) entorno.ir(destino)
  else entorno.recargar()

  return true
}

interface RouterConErrores {
  onError: (manejador: (error: unknown, destino: { fullPath: string }) => void) => unknown
}

/** Engancha la recarga al router y al aviso de precarga de Vite. */
export function activarRecargaTrasDespliegue(router: RouterConErrores): void {
  router.onError((error, destino) => {
    if (esErrorDeCargaDePantalla(error)) recargarUnaVez(destino?.fullPath)
  })

  /* Vite lanza `vite:preloadError` cuando falla la precarga de un archivo
     (también el CSS de una pantalla). Si se recarga, se evita que el error
     llegue a la consola y a Sentry como si fuera un fallo de la aplicación. */
  window.addEventListener('vite:preloadError', (evento) => {
    if (recargarUnaVez()) evento.preventDefault()
  })
}
