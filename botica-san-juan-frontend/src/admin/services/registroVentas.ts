import api from '@/services/api'

/**
 * Registro de ventas del contador y paquete contable del mes.
 *
 * Las descargas van por el cliente HTTP como blob: un <a href> directo no
 * llevaría el token de sesión.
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

const NOMBRES_POR_DEFECTO: Record<FormatoRegistro, string> = {
  xlsx: 'registro-ventas.xlsx',
  csv: 'registro-ventas.csv',
  paquete: 'paquete-contable.zip',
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

export async function descargarRegistro(formato: FormatoRegistro, periodo: PeriodoRegistro): Promise<string> {
  const res = await api.get(`/reportes/registro-ventas/${formato}`, {
    params: parametros(periodo),
    responseType: 'blob',
    timeout: 120000,
  })
  const nombre = nombreDeArchivo(res.headers?.['content-disposition'], NOMBRES_POR_DEFECTO[formato])
  const url = URL.createObjectURL(new Blob([res.data], { type: TIPOS_MIME[formato] }))
  const enlace = document.createElement('a')
  enlace.href = url
  enlace.download = nombre
  document.body.appendChild(enlace)
  enlace.click()
  document.body.removeChild(enlace)
  URL.revokeObjectURL(url)
  return nombre
}
