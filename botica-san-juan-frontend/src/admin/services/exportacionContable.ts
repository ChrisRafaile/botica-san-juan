/**
 * Exportaciones contables: nombres por periodo, carpeta ordenada en la app de
 * escritorio, resumen para WhatsApp y registro de la última exportación.
 *
 * El contador recibe el Excel de ventas del mes por WhatsApp el 1ro de cada
 * mes. En el navegador el archivo cae en Descargas; en la caja (Tauri) se
 * guarda en `Documentos\Botica San Juan\Contabilidad\{AAAA}\{MM}-{Mes}\` o en
 * la carpeta base elegida en Configuración (ver `src-tauri/src/contabilidad.rs`).
 */
import { esEscritorio } from '@/services/impresionNativa'

export type FormatoExportacion = 'xlsx' | 'csv' | 'paquete'

export interface PeriodoExportacion {
  mes?: string
  desde?: string
  hasta?: string
  incluir_notas_venta?: boolean
}

export interface ResumenExportacion {
  comprobantes: number
  base_gravada: number
  exonerado: number
  inafecto: number
  igv: number
  total: number
}

const MESES = [
  'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
  'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
]

/* ------------------------------------------------------------------ periodo */

/** Año y mes de `AAAA-MM` o `AAAA-MM-DD` (ya validado). */
function anioYMes(iso: string): [number, number] {
  return [Number(iso.slice(0, 4)), Number(iso.slice(5, 7))]
}

/** Último día del mes `AAAA-MM`, como `AAAA-MM-DD`. */
function finDeMes(anio: number, mes: number): string {
  const dia = new Date(Date.UTC(anio, mes, 0)).getUTCDate()
  return `${anio}-${String(mes).padStart(2, '0')}-${String(dia).padStart(2, '0')}`
}

/** Rango efectivo, igual que lo resuelve la API (`hasta` vacío = fin del mes de `desde`). */
export function rangoEfectivo(periodo: PeriodoExportacion): { desde: string; hasta: string } | null {
  if (periodo.mes && /^\d{4}-\d{2}$/.test(periodo.mes)) {
    const [anio, mes] = anioYMes(periodo.mes)
    return { desde: `${periodo.mes}-01`, hasta: finDeMes(anio, mes) }
  }
  if (periodo.desde && /^\d{4}-\d{2}-\d{2}$/.test(periodo.desde)) {
    const [anio, mes] = anioYMes(periodo.desde)
    return { desde: periodo.desde, hasta: periodo.hasta || finDeMes(anio, mes) }
  }
  return null
}

/**
 * `AAAA-MM` si el rango es un mes completo; si no, `AAAA-MM-DD_al_AAAA-MM-DD`.
 * Es el mismo criterio que `RegistroVentasService::etiquetaPeriodo` en la API.
 */
export function etiquetaPeriodo(periodo: PeriodoExportacion): string {
  const rango = rangoEfectivo(periodo)
  if (!rango) return ''
  const [anio, mes] = anioYMes(rango.desde)
  const mesCompleto = rango.desde.endsWith('-01') && rango.hasta === finDeMes(anio, mes)
  return mesCompleto ? rango.desde.slice(0, 7) : `${rango.desde}_al_${rango.hasta}`
}

/** «Noviembre 2026», o «01/11/2026 al 15/11/2026» para un rango. */
export function periodoLegible(periodo: PeriodoExportacion): string {
  const rango = rangoEfectivo(periodo)
  if (!rango) return ''
  const etiqueta = etiquetaPeriodo(periodo)
  if (/^\d{4}-\d{2}$/.test(etiqueta)) {
    const [anio, mes] = anioYMes(etiqueta)
    return `${MESES[mes - 1]} ${anio}`
  }
  const dma = (iso: string) => iso.split('-').reverse().join('/')
  return `${dma(rango.desde)} al ${dma(rango.hasta)}`
}

/** Año y mes de la carpeta donde se guarda (el del inicio del periodo). */
export function anioMesDeCarpeta(periodo: PeriodoExportacion): { anio: number; mes: number } | null {
  const rango = rangoEfectivo(periodo)
  if (!rango) return null
  const [anio, mes] = anioYMes(rango.desde)
  return { anio, mes }
}

export function nombreExportacion(formato: FormatoExportacion, periodo: PeriodoExportacion): string {
  const etiqueta = etiquetaPeriodo(periodo)
  if (formato === 'paquete') return `Paquete_Contable_${etiqueta}.zip`
  const base = periodo.incluir_notas_venta ? 'Registro_Ventas_Interno_' : 'Registro_Ventas_'
  return `${base}${etiqueta}.${formato}`
}

/** `AAAA-MM` del mes anterior a `fecha`, en hora de Lima. */
export function mesAnteriorLima(fecha = new Date()): string {
  const partes = new Intl.DateTimeFormat('en-US', { timeZone: 'America/Lima', year: 'numeric', month: '2-digit' })
    .formatToParts(fecha)
  let anio = Number(partes.find((p) => p.type === 'year')?.value)
  let mes = Number(partes.find((p) => p.type === 'month')?.value) - 1
  if (mes === 0) {
    mes = 12
    anio -= 1
  }
  return `${anio}-${String(mes).padStart(2, '0')}`
}

/* ------------------------------------------------------------ resumen texto */

const soles = (n: number) =>
  `S/ ${n.toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

/** Texto listo para pegar en WhatsApp junto al Excel (los asteriscos son negrita allí). */
export function resumenParaWhatsapp(periodo: PeriodoExportacion, resumen: ResumenExportacion): string {
  const lineas = [
    `*Registro de ventas · ${periodoLegible(periodo)}*`,
    `Botica San Juan`,
    '',
    `Comprobantes emitidos: ${resumen.comprobantes}`,
    `Base gravada: ${soles(resumen.base_gravada)}`,
    `Exonerado: ${soles(resumen.exonerado)}`,
  ]
  if (resumen.inafecto > 0) lineas.push(`Inafecto: ${soles(resumen.inafecto)}`)
  lineas.push(`IGV: ${soles(resumen.igv)}`, `*Total: ${soles(resumen.total)}*`)
  return lineas.join('\n')
}

export async function copiarAlPortapapeles(texto: string): Promise<void> {
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(texto)
      return
    }
  } catch {
    /* Sin permiso del portapapeles: se prueba el método antiguo. */
  }
  const area = document.createElement('textarea')
  area.value = texto
  area.setAttribute('readonly', '')
  area.style.position = 'fixed'
  area.style.opacity = '0'
  document.body.appendChild(area)
  area.select()
  const copiado = document.execCommand('copy')
  document.body.removeChild(area)
  if (!copiado) throw new Error('No se pudo copiar al portapapeles.')
}

/* ------------------------------------------------------------ configuración */

export interface ConfiguracionContable {
  /** Vacío = `Documentos\Botica San Juan\Contabilidad`. */
  carpetaBase: string
  /** Generar el Excel del mes anterior al entrar en un mes nuevo. */
  autoGenerar: boolean
}

const CLAVE_CONFIGURACION = 'botica:contabilidad:configuracion'
const CLAVE_EXPORTACIONES = 'botica:contabilidad:exportaciones'

export function leerConfiguracionContable(): ConfiguracionContable {
  const porDefecto: ConfiguracionContable = { carpetaBase: '', autoGenerar: esEscritorio() }
  try {
    const guardada = JSON.parse(localStorage.getItem(CLAVE_CONFIGURACION) ?? 'null') as Partial<ConfiguracionContable> | null
    if (!guardada) return porDefecto
    return {
      carpetaBase: typeof guardada.carpetaBase === 'string' ? guardada.carpetaBase : '',
      autoGenerar: typeof guardada.autoGenerar === 'boolean' ? guardada.autoGenerar : porDefecto.autoGenerar,
    }
  } catch {
    return porDefecto
  }
}

export function guardarConfiguracionContable(configuracion: ConfiguracionContable): void {
  try {
    localStorage.setItem(CLAVE_CONFIGURACION, JSON.stringify({
      carpetaBase: configuracion.carpetaBase.trim(),
      autoGenerar: configuracion.autoGenerar,
    }))
  } catch {
    /* Sin almacenamiento: queda la configuración por defecto. */
  }
}

/* ------------------------------------------------- registro de exportaciones */

export interface ExportacionRegistrada {
  /** Milisegundos desde 1970. */
  fecha: number
  archivo: string
  ruta?: string
}

type MapaExportaciones = Record<string, ExportacionRegistrada>

function leerMapa(): MapaExportaciones {
  try {
    return (JSON.parse(localStorage.getItem(CLAVE_EXPORTACIONES) ?? '{}') as MapaExportaciones) ?? {}
  } catch {
    return {}
  }
}

/** Última exportación de un periodo (`AAAA-MM` o rango) en este equipo. */
export function ultimaExportacion(etiqueta: string): ExportacionRegistrada | null {
  return leerMapa()[etiqueta] ?? null
}

export function registrarExportacion(etiqueta: string, archivo: string, ruta?: string, fecha = Date.now()): ExportacionRegistrada {
  const registro: ExportacionRegistrada = { fecha, archivo, ...(ruta ? { ruta } : {}) }
  try {
    const mapa = leerMapa()
    mapa[etiqueta] = registro
    localStorage.setItem(CLAVE_EXPORTACIONES, JSON.stringify(mapa))
  } catch {
    /* Sin almacenamiento: el indicador no se mostrará. */
  }
  return registro
}

/* --------------------------------------------------------- escritorio (Tauri) */

export interface ArchivoGuardado {
  ruta: string
  carpeta: string
}

export interface EstadoArchivo {
  ruta: string
  existe: boolean
  modificado_ms: number | null
}

async function invocar<T>(comando: string, argumentos?: Record<string, unknown> | Uint8Array, opciones?: { headers: Record<string, string> }): Promise<T> {
  const { invoke } = await import('@tauri-apps/api/core')
  return invoke<T>(comando, argumentos, opciones)
}

function leerBytes(contenido: Blob): Promise<ArrayBuffer> {
  if (typeof contenido.arrayBuffer === 'function') return contenido.arrayBuffer()
  return new Promise((resolver, rechazar) => {
    const lector = new FileReader()
    lector.onload = () => resolver(lector.result as ArrayBuffer)
    lector.onerror = () => rechazar(lector.error ?? new Error('No se pudo leer el archivo.'))
    lector.readAsArrayBuffer(contenido)
  })
}

const carpetaBaseOpcional = () => leerConfiguracionContable().carpetaBase.trim() || null

/** Guarda el archivo en la carpeta contable del periodo y devuelve su ruta. */
export async function guardarEnCarpetaContable(
  contenido: Blob,
  nombre: string,
  periodo: PeriodoExportacion,
): Promise<ArchivoGuardado> {
  const carpeta = anioMesDeCarpeta(periodo)
  if (!carpeta) throw new Error('Periodo no válido.')
  const bytes = new Uint8Array(await leerBytes(contenido))
  const cabeceras: Record<string, string> = {
    'x-nombre': encodeURIComponent(nombre),
    'x-anio': String(carpeta.anio),
    'x-mes': String(carpeta.mes),
  }
  const base = carpetaBaseOpcional()
  if (base) cabeceras['x-carpeta-base'] = encodeURIComponent(base)
  return invocar<ArchivoGuardado>('guardar_exportacion_contable', bytes, { headers: cabeceras })
}

export async function estadoEnCarpetaContable(nombre: string, periodo: PeriodoExportacion): Promise<EstadoArchivo | null> {
  const carpeta = anioMesDeCarpeta(periodo)
  if (!esEscritorio() || !carpeta) return null
  return invocar<EstadoArchivo>('estado_exportacion_contable', {
    carpetaBase: carpetaBaseOpcional(),
    anio: carpeta.anio,
    mes: carpeta.mes,
    nombre,
  })
}

/** Abre la carpeta del periodo (o la base, sin periodo) en el Explorador. */
export async function abrirCarpetaContable(periodo?: PeriodoExportacion): Promise<string> {
  const carpeta = periodo ? anioMesDeCarpeta(periodo) : null
  return invocar<string>('abrir_carpeta_contable', {
    carpetaBase: carpetaBaseOpcional(),
    anio: carpeta?.anio ?? null,
    mes: carpeta?.mes ?? null,
  })
}

/** Abre el Explorador con el archivo seleccionado. */
export async function mostrarEnExplorador(ruta: string): Promise<void> {
  await invocar<void>('mostrar_en_explorador', { ruta })
}
