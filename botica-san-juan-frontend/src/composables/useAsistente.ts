import { onUnmounted, ref } from 'vue'
import api from '@/services/api'

/* ---- Respuestas enriquecidas ----
   El backend puede acompañar la respuesta con bloques estructurados (listas,
   mini-tablas, enlaces internos) y con sugerencias de seguimiento. Todo es
   opcional: si no llegan, el chat funciona igual que antes. Se validan aquí
   porque se pintan como texto y enlaces del router, nunca como HTML. */
export type BloqueAsistente =
  | { tipo: 'lista'; titulo?: string; items: string[] }
  | { tipo: 'tabla'; titulo?: string; columnas: string[]; filas: string[][] }
  | { tipo: 'enlaces'; items: { texto: string; ruta: string }[] }

export interface ChipAsistente {
  etiqueta: string
  consulta: string
}

export interface MensajeAsistente {
  id: number
  role: 'user' | 'assistant'
  content: string
  bloques?: BloqueAsistente[]
  sugerencias?: string[]
}

/** Atajos para el personal cuando el backend no manda los suyos. */
export const CHIPS_POR_DEFECTO: ChipAsistente[] = [
  { etiqueta: 'Envíos SUNAT pendientes', consulta: '¿Qué comprobantes tienen el envío a SUNAT pendiente?' },
  { etiqueta: 'Productos agotados / bajo stock', consulta: '¿Qué productos están agotados o con stock bajo?' },
  { etiqueta: 'Lotes por vencer (30 días)', consulta: '¿Qué lotes vencen en los próximos 30 días?' },
  { etiqueta: 'Ventas de hoy por medio de pago', consulta: '¿Cuánto se vendió hoy por cada medio de pago?' },
  { etiqueta: 'Más vendidos', consulta: '¿Cuáles son los productos más vendidos?' },
  { etiqueta: '¿Cómo cierro caja?', consulta: '¿Cómo cierro caja?' },
  { etiqueta: '¿Cómo edito el monto inicial?', consulta: '¿Cómo edito el monto inicial de la caja?' },
  { etiqueta: '¿Cómo escaneo un código?', consulta: '¿Cómo escaneo un código de barras?' },
]

const MAX_FILAS_TABLA = 50
const MAX_ITEMS = 30

function textos(valor: unknown, max = MAX_ITEMS): string[] {
  if (!Array.isArray(valor)) return []
  return valor
    .filter((v) => typeof v === 'string' || typeof v === 'number')
    .map((v) => String(v).trim())
    .filter((v) => v !== '')
    .slice(0, max)
}

/**
 * Solo rutas internas de la app: «/admin/caja», nunca «//otro.sitio» ni
 * «javascript:». La barra invertida tampoco: el navegador lee «/\otro.sitio»
 * como «//otro.sitio» y el enlace de respaldo (<a href>) saldría de la app.
 */
export function esRutaInterna(ruta: unknown): ruta is string {
  return typeof ruta === 'string' && /^\/(?![/\\])[^\s\\]*$/.test(ruta.trim())
}

export function normalizarBloques(crudos: unknown): BloqueAsistente[] {
  if (!Array.isArray(crudos)) return []
  const bloques: BloqueAsistente[] = []

  for (const crudo of crudos) {
    if (!crudo || typeof crudo !== 'object') continue
    const b = crudo as Record<string, unknown>
    const titulo = typeof b.titulo === 'string' && b.titulo.trim() !== '' ? b.titulo.trim() : undefined

    if (b.tipo === 'lista') {
      const items = textos(b.items)
      if (items.length) bloques.push({ tipo: 'lista', titulo, items })
    } else if (b.tipo === 'tabla') {
      const columnas = textos(b.columnas, 12)
      const filas = Array.isArray(b.filas)
        ? b.filas
          .filter((f): f is unknown[] => Array.isArray(f))
          .slice(0, MAX_FILAS_TABLA)
          .map((f) => f.slice(0, Math.max(columnas.length, 1)).map((c) => (c === null || c === undefined ? '' : String(c))))
        : []
      if (columnas.length && filas.length) bloques.push({ tipo: 'tabla', titulo, columnas, filas })
    } else if (b.tipo === 'enlaces') {
      const items = Array.isArray(b.items)
        ? b.items
          .filter((i): i is { texto: unknown; ruta: unknown } => Boolean(i) && typeof i === 'object')
          .filter((i) => typeof i.texto === 'string' && i.texto.trim() !== '' && esRutaInterna(i.ruta))
          .slice(0, MAX_ITEMS)
          .map((i) => ({ texto: String(i.texto).trim(), ruta: String(i.ruta).trim() }))
        : []
      if (items.length) bloques.push({ tipo: 'enlaces', items })
    }
  }

  return bloques
}

export function normalizarChips(crudos: unknown): ChipAsistente[] {
  if (!Array.isArray(crudos)) return []
  return crudos
    .filter((c): c is Record<string, unknown> => Boolean(c) && typeof c === 'object')
    .map((c) => {
      const etiqueta = typeof c.etiqueta === 'string' ? c.etiqueta.trim() : ''
      const consulta = typeof c.consulta === 'string' && c.consulta.trim() !== '' ? c.consulta.trim() : etiqueta
      return { etiqueta, consulta }
    })
    .filter((c) => c.etiqueta !== '' && c.consulta.length >= 2)
    .slice(0, 10)
}

export interface FilaImportacionPrevia {
  fila: number
  producto: string
  concentracion: string
  laboratorio: string
  lote: string
  fecha_vencimiento: string
  stock: number
  precio_venta: number
  accion: 'crear_producto_y_lote' | 'agregar_lote' | 'actualizar_lote'
}

export interface PrevisualizacionImportacion {
  formato: 'xlsx' | 'csv'
  token_confirmacion: string | null
  expira_en_minutos: number | null
  resumen: {
    total_filas: number
    validas: number
    con_errores: number
    duplicados: number
    advertencias: number
  }
  filas_validas: FilaImportacionPrevia[]
  duplicados: Array<{ fila: number; tipo: string; producto: string; lote: string; mensaje: string }>
  advertencias: Array<{ fila: number; mensaje: string }>
  errores: Array<{ fila: number; mensaje: string }>
}

export interface ResultadoImportacion {
  filas_procesadas: number
  productos_creados: number
  productos_actualizados: number
  lotes_creados: number
  lotes_actualizados: number
  unidades_ingresadas: number
  evento_id: number
}

export interface OpcionesAsistente {
  /**
   * Personal (administrador o farmacéutico): el backend responde las consultas
   * operativas (stock, vencimientos, caja, SUNAT) aunque no haya IA
   * configurada, así que puede escribir aunque `habilitado` sea false.
   */
  esPersonal?: () => boolean
}

export const AVISO_SIN_IA_PERSONAL =
  'Esa pregunta necesita el asistente de IA, que no está configurado en el servidor. ' +
  'Prueba con una consulta operativa: stock, vencimientos, ventas, caja o envíos a SUNAT.'

export function useAsistente(opciones: OpcionesAsistente = {}) {
  const esPersonal = () => opciones.esPersonal?.() ?? false
  const habilitado = ref<boolean | null>(null)
  const cargando = ref(false)
  const importando = ref(false)
  const error = ref<string | null>(null)
  const mensajes = ref<MensajeAsistente[]>([])
  const previsualizacion = ref<PrevisualizacionImportacion | null>(null)
  const nombreArchivoImportacion = ref<string | null>(null)
  /** Atajos contextuales que manda el backend en /asistente/estado (opcional). */
  const chips = ref<ChipAsistente[]>([])

  let controladorActual: AbortController | null = null
  let secuencia = 1

  function cancelar() {
    if (controladorActual) {
      controladorActual.abort()
      controladorActual = null
    }
  }

  async function verificarEstado(): Promise<void> {
    cancelar()
    controladorActual = new AbortController()
    try {
      const { data } = await api.get<{ habilitado: boolean; chips?: unknown }>('/asistente/estado', {
        signal: controladorActual.signal,
      })
      habilitado.value = Boolean(data.habilitado)
      chips.value = normalizarChips(data.chips)
    } catch (err: unknown) {
      if ((err as { name?: string })?.name === 'CanceledError') return
      habilitado.value = false
    } finally {
      controladorActual = null
    }
  }

  async function enviar(texto: string): Promise<void> {
    const limpio = texto.trim()
    if (limpio.length < 2 || cargando.value) return
    if (habilitado.value === false && !esPersonal()) return

    error.value = null
    const historial = mensajes.value.slice(-10).map((m) => ({
      role: m.role,
      content: m.content,
    }))

    mensajes.value.push({
      id: secuencia++,
      role: 'user',
      content: limpio,
    })

    cancelar()
    controladorActual = new AbortController()
    cargando.value = true

    try {
      const { data } = await api.post<{ respuesta: string; bloques?: unknown; sugerencias?: unknown }>(
        '/asistente/mensajes',
        { mensaje: limpio, historial },
        { signal: controladorActual.signal },
      )
      const bloques = normalizarBloques(data.bloques)
      const sugerencias = textos(data.sugerencias, 6).filter((t) => t.length >= 2)
      mensajes.value.push({
        id: secuencia++,
        role: 'assistant',
        content: typeof data.respuesta === 'string' ? data.respuesta : '',
        ...(bloques.length ? { bloques } : {}),
        ...(sugerencias.length ? { sugerencias } : {}),
      })
    } catch (err: unknown) {
      if ((err as { name?: string })?.name === 'CanceledError') return
      const resp = (err as { response?: { status?: number; data?: { message?: string } } })?.response
      if (resp?.status === 503) {
        /* Al personal no se le bloquea el chat: las consultas operativas
           siguen funcionando sin IA. Solo se le explica qué pasó. */
        if (esPersonal()) {
          error.value = AVISO_SIN_IA_PERSONAL
          return
        }
        habilitado.value = false
      }
      error.value =
        resp?.data?.message ??
        'No se pudo obtener respuesta del asistente. Inténtalo de nuevo.'
    } finally {
      cargando.value = false
      controladorActual = null
    }
  }

  async function previsualizarImportacion(archivo: File): Promise<void> {
    if (importando.value) return

    error.value = null
    cancelar()
    controladorActual = new AbortController()
    importando.value = true

    const formData = new FormData()
    formData.append('archivo', archivo)

    try {
      const { data } = await api.post<PrevisualizacionImportacion>(
        '/asistente/importaciones/previsualizar',
        formData,
        { signal: controladorActual.signal },
      )
      previsualizacion.value = data
      nombreArchivoImportacion.value = archivo.name
    } catch (err: unknown) {
      if ((err as { name?: string })?.name === 'CanceledError') return
      const resp = (err as {
        response?: { data?: { message?: string; errors?: Record<string, string[]> } }
      })?.response
      const primerError = resp?.data?.errors
        ? Object.values(resp.data.errors).flat()[0]
        : undefined
      error.value =
        primerError ??
        resp?.data?.message ??
        'No se pudo procesar el archivo de inventario.'
    } finally {
      importando.value = false
      controladorActual = null
    }
  }

  async function confirmarImportacion(): Promise<void> {
    const token = previsualizacion.value?.token_confirmacion
    if (!token || importando.value) return

    error.value = null
    cancelar()
    controladorActual = new AbortController()
    importando.value = true

    try {
      const { data } = await api.post<{
        message: string
        resultado: ResultadoImportacion
      }>(
        '/asistente/importaciones/confirmar',
        { token_confirmacion: token },
        { signal: controladorActual.signal },
      )

      const r = data.resultado
      mensajes.value.push({
        id: secuencia++,
        role: 'assistant',
        content: `**Importación confirmada:** ${r.filas_procesadas} fila(s) procesada(s), ${r.productos_creados} producto(s) nuevo(s), ${r.lotes_creados + r.lotes_actualizados} lote(s) y ${r.unidades_ingresadas} unidades ingresadas.`,
      })
      previsualizacion.value = null
      nombreArchivoImportacion.value = null
    } catch (err: unknown) {
      if ((err as { name?: string })?.name === 'CanceledError') return
      const resp = (err as { response?: { data?: { message?: string } } })?.response
      error.value =
        resp?.data?.message ??
        'No se pudo confirmar la importación. Vuelve a subir el archivo.'
    } finally {
      importando.value = false
      controladorActual = null
    }
  }

  async function cancelarImportacion(): Promise<void> {
    const token = previsualizacion.value?.token_confirmacion
    previsualizacion.value = null
    nombreArchivoImportacion.value = null

    if (!token) return
    try {
      await api.post('/asistente/importaciones/cancelar', {
        token_confirmacion: token,
      })
    } catch {
      // El token caduca automáticamente en caché si falla la limpieza.
    }
  }

  function limpiar() {
    cancelar()
    mensajes.value = []
    previsualizacion.value = null
    nombreArchivoImportacion.value = null
    error.value = null
  }

  onUnmounted(() => {
    cancelar()
  })

  return {
    habilitado,
    cargando,
    importando,
    error,
    mensajes,
    previsualizacion,
    nombreArchivoImportacion,
    chips,
    verificarEstado,
    enviar,
    previsualizarImportacion,
    confirmarImportacion,
    cancelarImportacion,
    limpiar,
    cancelar,
  }
}
