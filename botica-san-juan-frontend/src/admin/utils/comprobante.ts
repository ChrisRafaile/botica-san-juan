/**
 * Reglas de SUNAT para elegir comprobante en el mostrador.
 *
 * Son las mismas que aplica el servidor (ComprobanteService::resolverTipo),
 * que responde 422 y no registra la venta si no se cumplen. Se repiten aquí
 * solo para avisar antes de cobrar, no para sustituir esa comprobación.
 */
import type { TipoComprobante } from '@/offline/tipos'

/** Una boleta de más de este importe debe identificar al comprador. */
export const UMBRAL_BOLETA_IDENTIFICADA = 700

export interface DatosComprobante {
  tipo: TipoComprobante
  tipoDocumento: string
  documento: string | null | undefined
  nombre: string | null | undefined
  total: number
}

/** RUC de 11 dígitos; un DNI o C.E. declarados nunca cuentan como RUC. */
export function tieneRuc(tipoDocumento: string, documento: string | null | undefined): boolean {
  if (tipoDocumento === 'dni' || tipoDocumento === 'ce') return false
  return (documento ?? '').replace(/\D/g, '').length === 11
}

export function puedeFactura(d: Omit<DatosComprobante, 'tipo' | 'total'>): boolean {
  return tieneRuc(d.tipoDocumento, d.documento) && (d.nombre ?? '').trim() !== ''
}

/** Por qué no se puede emitir el comprobante elegido, o null si se puede. */
export function motivoNoEmitible(d: DatosComprobante): string | null {
  if (d.tipo === 'factura') {
    if (!tieneRuc(d.tipoDocumento, d.documento)) return 'La factura exige el RUC del cliente (11 dígitos).'
    if (!(d.nombre ?? '').trim()) return 'La factura exige la razón social del cliente.'
    return null
  }

  if (d.total > UMBRAL_BOLETA_IDENTIFICADA && !(d.documento ?? '').trim()) {
    return 'Una boleta de más de S/ 700 exige el documento del cliente (DNI, C.E. o RUC).'
  }

  return null
}

/* ------------------------------------------------------------------------
 * Código QR de la representación impresa
 *
 * Se dibuja en el navegador con la librería `qrcode`: ninguna imagen se pide
 * a un servicio externo, así que funciona sin internet y no se filtran los
 * datos del cliente a terceros. Los campos vienen del servidor
 * (GET /facturacion/documentos/{id}/qr), que es quien conoce el IGV cuadrado
 * y el valor resumen de la firma; aquí solo se ordenan y se codifican.
 * --------------------------------------------------------------------- */

/** Los diez campos del QR, en el orden que fija la SUNAT. */
export interface CamposQrSunat {
  ruc: string
  /** Catálogo 01: 01 factura, 03 boleta. */
  tipo: string
  serie: string
  correlativo: string
  igv: string
  total: string
  /** AAAA-MM-DD */
  fecha: string
  /** Catálogo 06: 1 DNI, 6 RUC, 4 CE, - sin documento. */
  tipo_doc_cliente: string
  num_doc_cliente: string
  /** Valor resumen del XML firmado; vacío si aún no se firmó. */
  hash: string
}

const ORDEN_QR: (keyof CamposQrSunat)[] = [
  'ruc', 'tipo', 'serie', 'correlativo', 'igv', 'total',
  'fecha', 'tipo_doc_cliente', 'num_doc_cliente', 'hash',
]

/** Un importe siempre con dos decimales y punto, como lo lee la SUNAT. */
function importe(valor: string | number): string {
  const numero = typeof valor === 'number' ? valor : Number(String(valor).replace(',', '.'))
  return Number.isFinite(numero) ? numero.toFixed(2) : String(valor)
}

/**
 * RUC|TIPO|SERIE|CORRELATIVO|IGV|TOTAL|FECHA|TIPO_DOC_CLI|NUM_DOC_CLI|HASH
 *
 * Una barra dentro de un campo partiría la lectura, así que se retira.
 */
export function cadenaQrSunat(campos: CamposQrSunat): string {
  const normalizados: CamposQrSunat = {
    ...campos,
    correlativo: String(campos.correlativo).padStart(8, '0'),
    igv: importe(campos.igv),
    total: importe(campos.total),
    tipo_doc_cliente: campos.tipo_doc_cliente || '-',
    num_doc_cliente: campos.num_doc_cliente || '-',
    hash: campos.hash ?? '',
  }
  return ORDEN_QR.map(clave => String(normalizados[clave] ?? '').split('|').join('').trim()).join('|')
}

/**
 * El QR como imagen PNG en data URL, lista para un <img> o para imprimir.
 * Corrección de errores Q (25 %): sobrevive a un ticket térmico arrugado.
 */
export async function qrSunatDataUrl(campos: CamposQrSunat, tamano = 220): Promise<string> {
  const { toDataURL } = await import('qrcode')
  return toDataURL(cadenaQrSunat(campos), {
    errorCorrectionLevel: 'Q',
    margin: 1,
    width: tamano,
    color: { dark: '#000000', light: '#ffffff' },
  })
}
