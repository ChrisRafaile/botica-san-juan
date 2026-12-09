import api from '@/services/api'
import { esEscritorio } from '@/services/impresionNativa'
import { etiquetaPeriodo, guardarEnCarpetaContable, nombreExportacion, registrarExportacion } from './exportacionContable'

/**
 * Registro de ventas del contador y paquete contable del mes.
 *
 * Las descargas van por el cliente HTTP como blob: un <a href> directo no
 * llevaría el token de sesión. En el navegador se bajan a Descargas; en la
 * app de escritorio se guardan en la carpeta contable del mes.
 */

export type FormatoRegistro = 'xlsx' | 'csv' | 'paquete'

export interface PeriodoRegistro {
  mes?: string
  desde?: string
  hasta?: string
  incluir_notas_venta?: boolean
}

export interface FilaRegistro {
  fecha_emision: string
  tipo_comprobante: string
  serie: string
  numero: number
  tipo_documento_cliente: string
  numero_documento_cliente: string
  cliente: string
  base_gravada: number
  exonerado: number
  inafecto: number
  igv: number
  total: number
  estado_sunat: string
}

export interface ResumenRegistro {
  comprobantes: number
  base_gravada: number
  exonerado: number
  inafecto: number
  igv: number
  total: number
  por_estado: Record<string, number>
}

export interface RespuestaRegistro {
  periodo: { desde: string; hasta: string }
  resumen: ResumenRegistro
  avisos: string[]
  data: FilaRegistro[]
}

const TIPOS_MIME: Record<FormatoRegistro, string> = {
  xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  csv: 'text/csv;charset=utf-8',
  paquete: 'application/zip',
}

function parametros(periodo: PeriodoRegistro): Record<string, string> {
  const p: Record<string, string> = {}
  if (periodo.mes) p.mes = periodo.mes
  if (!periodo.mes && periodo.desde) p.desde = periodo.desde
  if (!periodo.mes && periodo.hasta) p.hasta = periodo.hasta
  if (periodo.incluir_notas_venta) p.incluir_notas_venta = '1'
  return p
}

export function nombreDeArchivo(cabecera: unknown, porDefecto: string): string {
  const coincidencia = typeof cabecera === 'string' ? /filename="?([^";]+)"?/i.exec(cabecera) : null
  return coincidencia?.[1] ?? porDefecto
}

export async function consultarRegistro(periodo: PeriodoRegistro): Promise<RespuestaRegistro> {
  const { data } = await api.get<RespuestaRegistro>('/reportes/registro-ventas', { params: parametros(periodo) })
  return data
}

export interface ResultadoDescarga {
  nombre: string
  /** Solo en escritorio: ruta completa del archivo guardado. */
  ruta?: string
  carpeta?: string
}

/** Pide el archivo a la API; el nombre lleva el periodo (`Registro_Ventas_2026-11.xlsx`). */
export async function obtenerArchivoRegistro(formato: FormatoRegistro, periodo: PeriodoRegistro): Promise<{ blob: Blob; nombre: string }> {
  const res = await api.get(`/reportes/registro-ventas/${formato}`, {
    params: parametros(periodo),
    responseType: 'blob',
    timeout: 120000,
  })
  // El nombre se arma aquí con el mismo criterio que la API: así sale bien
  // aunque la API desplegada aún mande el nombre antiguo.
  const nombre = nombreExportacion(formato, periodo)
  return { blob: new Blob([res.data], { type: TIPOS_MIME[formato] }), nombre }
}

function bajarEnNavegador(blob: Blob, nombre: string): void {
  const url = URL.createObjectURL(blob)
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = nombre
  document.body.appendChild(enlace)
  enlace.click()
  document.body.removeChild(enlace)
  URL.revokeObjectURL(url)
}

export async function descargarRegistro(formato: FormatoRegistro, periodo: PeriodoRegistro): Promise<ResultadoDescarga> {
  const { blob, nombre } = await obtenerArchivoRegistro(formato, periodo)
  if (esEscritorio()) {
    const guardado = await guardarEnCarpetaContable(blob, nombre, periodo)
    registrarExportacion(etiquetaPeriodo(periodo), nombre, guardado.ruta)
    return { nombre, ruta: guardado.ruta, carpeta: guardado.carpeta }
  }
  bajarEnNavegador(blob, nombre)
  registrarExportacion(etiquetaPeriodo(periodo), nombre)
  return { nombre }
}
