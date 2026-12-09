import axios from 'axios'
import type { InternalAxiosRequestConfig, AxiosResponse, AxiosError } from 'axios'
import logger from '@/utils/logger'
import notificaciones from '@/composables/useNotificaciones'

/**
 * Cliente HTTP unico de la aplicacion.
 *
 * La URL de la API se toma de la variable de entorno VITE_API_URL para que el
 * mismo build funcione en desarrollo, en la aplicacion de escritorio y en
 * produccion. Ver .env.example.
 */
const baseURL = import.meta.env.VITE_API_URL ?? '/api'

const api = axios.create({
  baseURL,
  timeout: Number(import.meta.env.VITE_API_TIMEOUT ?? 20000),
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
})

if (import.meta.env.DEV) {
  logger.debug('Cliente API inicializado', { baseURL })
}

/** Rutas publicas donde no se debe forzar el cierre de sesion. */
const RUTAS_DE_AUTENTICACION = [
  '/login',
  '/register',
  '/forgot-password',
  /* Quien llega desde un correo no tiene sesion, y es lo normal: forzar el
     cierre de sesion ahi expulsaria de la pantalla justo a quien esta
     intentando recuperar su cuenta. */
  '/verificar-correo',
  '/restablecer-contrasena',
  /* El retorno de Google: se llega sin sesion y se sale con una. */
  '/auth/google',
]

/**
 * Lleva al login sin recargar la pagina.
 *
 * El router se importa aqui dentro y no arriba a proposito: este modulo lo
 * carga el propio router al arrancar, y una importacion normal cerraria el
 * circulo dejando uno de los dos sin inicializar. Con la importacion diferida
 * el router ya existe cuando hace falta, que es cuando caduca una sesion.
 *
 * Si por lo que sea no se pudiera cargar, se cae a la navegacion dura: perder
 * el estado es malo, quedarse atrapado en una pantalla sin sesion es peor.
 */
/**
 * Dice si la pantalla en la que esta el usuario exige sesion.
 *
 * Se le pregunta al router en vez de mantener una lista de rutas publicas
 * aqui: la lista se desincronizaria en cuanto alguien anada una pantalla, y
 * el fallo resultante —visitantes expulsados al login— es de los que nadie
 * reproduce hasta que un cliente se queja.
 *
 * Ante la duda devuelve false: dejar ver una pagina publica de mas es menos
 * grave que echar a quien solo queria mirar el catalogo.
 */
async function rutaActualExigeSesion(): Promise<boolean> {
  try {
    const { default: router } = await import('@/router')
    const coincidencias = router.resolve(window.location.pathname).matched
    return coincidencias.some(r => r.meta?.requiresAuth === true)
  } catch {
    return false
  }
}

async function redirigirALogin(rutaActual: string): Promise<void> {
  const destino = { path: '/login', query: { redirect: rutaActual } }

  try {
    const { default: router } = await import('@/router')
    await router.push(destino)
  } catch {
    window.location.href = `/login?redirect=${encodeURIComponent(rutaActual)}`
  }
}

/** Extrae los mensajes de validacion de una respuesta 422 de Laravel. */
function extraerErroresDeValidacion(datos: unknown): string[] {
  if (!datos || typeof datos !== 'object') return []
  const errores = (datos as { errors?: Record<string, string[]> }).errors
  if (!errores) return []
  return Object.values(errores).flat()
}

/** Obtiene el mensaje que envia el backend, si existe. */
function mensajeDelServidor(datos: unknown): string | undefined {
  if (!datos || typeof datos !== 'object') return undefined
  const mensaje = (datos as { message?: string }).message
  return typeof mensaje === 'string' && mensaje.trim() !== '' ? mensaje : undefined
}

// --------------------------------------------------------------------------
// Peticion: adjunta el token de sesion
// --------------------------------------------------------------------------
api.interceptors.request.use(
  (config: InternalAxiosRequestConfig): InternalAxiosRequestConfig => {
    const token = localStorage.getItem('auth_token')
    if (token) {
      config.headers.Authorization = `Bearer ${token}`
    }

    /* Un FormData jamas puede viajar como JSON.
       Esta instancia fija `Content-Type: application/json` por omision, y
       axios 1.x mira esa cabecera ANTES de enviar: en
       lib/defaults/index.js, si `hasJSONContentType` es cierto y el cuerpo es
       un FormData, lo pasa por `formDataToJSON` y manda texto. El archivo se
       quedaba en el navegador y Laravel respondia «Elige una imagen», que
       senala al usuario en vez de a la causa.
       Borrar la cabecera deja que el navegador escriba la suya con el
       `boundary`, que es la unica forma de que el multipart se pueda partir.
       Esto tambien sustituye al `multipart/form-data` escrito a mano en
       ProductModal y AdminSupplyView, que esquivaba el problema sin boundary. */
    if (typeof FormData !== 'undefined' && config.data instanceof FormData) {
      const cabeceras = config.headers as unknown as {
        delete?: (nombre: string) => void
      } & Record<string, unknown>

      if (typeof cabeceras.delete === 'function') {
        cabeceras.delete('Content-Type')
      } else {
        delete cabeceras['Content-Type']
      }
    }

    logger.debug('Peticion HTTP', {
      method: config.method?.toUpperCase(),
      url: `${config.baseURL ?? ''}${config.url ?? ''}`,
      autenticada: Boolean(token),
    })

    return config
  },
  (error: AxiosError) => {
    logger.error('Error al preparar la peticion', { error: error.message })
    return Promise.reject(error)
  },
)

// --------------------------------------------------------------------------
// Respuesta: manejo centralizado de errores
// --------------------------------------------------------------------------
/* Escrituras que pueden generar un aviso en la campanita (rechazo SUNAT,
   diferencia de caja, pedido nuevo…) o cambiar el stock. La bandeja escucha
   el evento y se refresca; las notificaciones mismas no se tocan aquí. */
const RUTAS_CON_AVISOS = /^\/?(pos|compras|caja|inventario|conteos|facturacion|pedidos|pagos|recetas|v1|productos)(\/|$)/
const METODOS_DE_ESCRITURA = new Set(['POST', 'PUT', 'PATCH', 'DELETE'])

function anunciarOperacion(config: InternalAxiosRequestConfig): void {
  const metodo = config.method?.toUpperCase() ?? ''
  const url = config.url ?? ''
  if (!METODOS_DE_ESCRITURA.has(metodo) || !RUTAS_CON_AVISOS.test(url)) return
  if (typeof window === 'undefined') return
  window.dispatchEvent(new CustomEvent('botica:operacion', { detail: { url } }))
}

api.interceptors.response.use(
  (response: AxiosResponse): AxiosResponse => {
    logger.debug('Respuesta HTTP', {
      status: response.status,
      url: response.config.url,
      method: response.config.method?.toUpperCase(),
    })
    anunciarOperacion(response.config)
    return response
  },
  async (error: AxiosError): Promise<AxiosError> => {
    const status = error.response?.status
    const datos = error.response?.data
    const url = error.config?.url

    logger.error('Error HTTP', {
      status,
      url,
      method: error.config?.method?.toUpperCase(),
      code: error.code,
      message: error.message,
    })

    // La peticion se cancelo de forma deliberada: no es un error del usuario.
    if (axios.isCancel(error)) {
      return Promise.reject(error)
    }

    /* Peticiones que preguntan, no que ejecutan.
       --------------------------------------------------------------------
       Algunas llamadas existen solo para averiguar si algo esta disponible,
       y su fallo es una respuesta valida, no una averia. El sondeo del boton
       de Google es el caso: responde 503 cuando no hay credenciales
       configuradas, que es exactamente lo que el boton necesita saber para
       no mostrarse.

       Sin esta salida, ese 503 disparaba el aviso rojo «Error en el servidor»
       en la pantalla de acceso de un entorno donde Google simplemente no esta
       configurado. El error se devuelve igual a quien llamo: lo que se omite
       es el aviso, no el fallo. */
    if (error.config?.headers?.['X-Silenciar-Aviso'] === '1') {
      return Promise.reject(error)
    }

    // Sin respuesta del servidor: caida de red, CORS o tiempo de espera agotado.
    if (!error.response) {
      const esTimeout = error.code === 'ECONNABORTED'
      notificaciones.error(
        esTimeout ? 'El servidor tardo demasiado en responder' : 'Sin conexion con el servidor',
        {
          detalle: esTimeout
            ? 'Vuelve a intentarlo. Si el problema persiste, avisa al administrador.'
            : 'Verifica tu conexion a internet o que el servicio este disponible.',
        },
      )
      return Promise.reject(error)
    }

    switch (status) {
      case 401: {
        const rutaActual = window.location.pathname
        const enPantallaDeAcceso = RUTAS_DE_AUTENTICACION.includes(rutaActual)
        const habiaSesion = Boolean(localStorage.getItem('auth_token'))

        /* El token se retira siempre: si el servidor lo rechaza, no sirve. */
        localStorage.removeItem('auth_token')

        /* ARREGLO: antes se expulsaba al login desde CUALQUIER ruta que no
           fuera de acceso, incluidas las publicas. Un visitante mirando el
           catalogo acababa en la pantalla de acceso con un aviso de sesion
           expirada, sin haber iniciado sesion nunca.
 
           Pasaba sobre todo en desarrollo, donde el navegador suele guardar un
           token viejo de alguna prueba: al arrancar, la aplicacion preguntaba
           por el perfil, recibia 401 —la respuesta correcta para quien no ha
           entrado— y se tomaba como sesion caida.
 
           Ahora solo se redirige si la ruta actual EXIGE sesion. En una ruta
           publica, un 401 unicamente significa que no hay sesion, y la pagina
           se sigue viendo. */
        if (enPantallaDeAcceso || !(await rutaActualExigeSesion())) {
          break
        }

        /* El carrito del punto de venta NO se borra aqui a proposito: sobrevive
           a la expiracion de sesion y se recupera al volver a entrar. En un
           mostrador, perder una venta a medio armar con el cliente delante es
           mucho peor que el trabajo de volver a iniciar sesion. */
        if (habiaSesion) {
          notificaciones.aviso(
            'Tu sesion expiro',
            'Vuelve a iniciar sesion. Si tenias una venta en curso, se recuperara.',
          )
        }

        /* Se navega con el router y no con window.location: una recarga
           completa tira todo el estado en memoria de la aplicacion. */
        void redirigirALogin(rutaActual)
        break
      }

      case 403:
        notificaciones.error('No tienes permiso para esta accion', {
          detalle:
            mensajeDelServidor(datos) ??
            'Esta operacion requiere el rol de administrador.',
        })
        break

      case 404:
        notificaciones.aviso(
          'No se encontro el recurso',
          mensajeDelServidor(datos) ?? 'Es posible que haya sido eliminado.',
        )
        break

      case 409:
        notificaciones.error('Conflicto con el estado actual', {
          detalle: mensajeDelServidor(datos) ?? 'Actualiza la pagina e intentalo de nuevo.',
        })
        break

      case 422: {
        const errores = extraerErroresDeValidacion(datos)
        notificaciones.error('Revisa los datos ingresados', {
          detalle: errores.length === 0 ? mensajeDelServidor(datos) : undefined,
          errores,
        })
        break
      }

      case 429:
        notificaciones.aviso(
          'Demasiados intentos',
          'Espera unos segundos antes de volver a intentarlo.',
        )
        break

      default:
        if (status !== undefined && status >= 500) {
          notificaciones.error('Error en el servidor', {
            detalle:
              'La operacion no pudo completarse. El incidente quedo registrado; ' +
              'si vuelve a ocurrir, avisa al administrador.',
          })
        }
        break
    }

    return Promise.reject(error)
  },
)

export default api
