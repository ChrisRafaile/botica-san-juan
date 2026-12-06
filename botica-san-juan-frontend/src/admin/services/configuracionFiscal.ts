/**
 * Configuración fiscal del emisor y del ticket térmico
 * (GET / PUT /configuracion/fiscal).
 *
 * Persiste en Neon (tabla `configuraciones`, clave `datos_fiscales`) los datos
 * oficiales de Boticas San Juan que salen en cada PDF, QR SUNAT y ticket POS.
 */
import api from '@/services/api'

export type AnchoTicket = '80mm' | '58mm'

export interface ConfiguracionFiscal {
  ruc: string
  razon_social: string
  nombre_comercial: string
  direccion: string
  telefono: string
  correo: string
  horario: string
  igv: number
  ancho_ticket: AnchoTicket
  impresora_termica: string
}

/** Colas de impresión térmica detectadas en el mostrador de la botica. */
export const IMPRESORAS_TERMICAS_BOTICA = [
  'F_ELECT METRITO',
  'TICKET METRITO',
] as const

export const CONFIGURACION_FISCAL_DEFECTO: ConfiguracionFiscal = {
  ruc: '10075148297',
  razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
  nombre_comercial: 'BOTICAS SAN JUAN',
  direccion: '',
  telefono: '',
  correo: '',
  horario: '',
  igv: 18,
  ancho_ticket: '80mm',
  impresora_termica: '',
}

const PREFIJOS_RUC = ['10', '15', '16', '17', '20'] as const
const PESOS_RUC = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2] as const

/**
 * Valida un RUC peruano ante la SUNAT: 11 dígitos, prefijo válido (10 persona
 * natural, 20 persona jurídica, 15/16/17 otros) y dígito verificador módulo 11.
 */
export function validarRucSunat(ruc: string): boolean {
  const limpio = ruc.trim()
  if (!/^\d{11}$/.test(limpio)) return false
  if (!(PREFIJOS_RUC as readonly string[]).includes(limpio.slice(0, 2))) return false

  let suma = 0
  for (let i = 0; i < PESOS_RUC.length; i++) {
    suma += Number(limpio[i]) * PESOS_RUC[i]!
  }

  const resto = 11 - (suma % 11)
  const verificador = resto === 10 ? 0 : resto === 11 ? 1 : resto

  return verificador === Number(limpio[10])
}

export async function obtenerConfiguracionFiscal(): Promise<ConfiguracionFiscal> {
  const { data } = await api.get<ConfiguracionFiscal>('/configuracion/fiscal')
  return data
}

export async function guardarConfiguracionFiscal(
  datos: Partial<ConfiguracionFiscal>,
): Promise<ConfiguracionFiscal> {
  const { data } = await api.put<ConfiguracionFiscal>('/configuracion/fiscal', datos)
  return data
}
