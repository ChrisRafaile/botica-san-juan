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
