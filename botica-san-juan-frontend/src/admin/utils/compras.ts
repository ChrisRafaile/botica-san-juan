/**
 * Cálculo de una línea de factura de compra.
 *
 * Es la misma aritmética que CompraService::calcularLinea() en el backend: el
 * formulario la usa para mostrar el importe mientras se escribe, pero lo que
 * se guarda lo calcula el servidor.
 *
 *   unidades = cantidad × factor            (1 caja × 28 = 28 unidades)
 *   neto     = cantidad × costo × (1 − descuento %)
 *   con IGV  → importe = neto,  valor = importe / 1.18
 *   sin IGV  → valor = neto,    importe = valor × 1.18
 *   costo por unidad = importe / unidades
 *
 * Un producto exonerado o inafecto no lleva IGV en ningún caso.
 */

export type CondicionPago = 'contra_entrega' | 'contado' | 'credito'
export type TipoDocumentoCompra = 'factura' | 'liquidacion' | 'boleta' | 'guia_remision'
export type TipoDescuento = 'pct' | 'monto'

export const TIPOS_DOCUMENTO_COMPRA: Record<TipoDocumentoCompra, string> = {
  factura: 'Factura de compra',
  liquidacion: 'Liquidación de compra',
  boleta: 'Boleta de compra',
  guia_remision: 'Guía de remisión',
}
export type EstadoCompra = 'borrador' | 'emitida' | 'recibida' | 'anulada'

export const CONDICIONES_PAGO: Record<CondicionPago, string> = {
  contra_entrega: 'Contra entrega',
  contado: 'Contado',
  credito: 'Crédito',
}

export const ESTADOS_COMPRA: Record<EstadoCompra, string> = {
  borrador: 'Borrador',
  emitida: 'Emitida',
  recibida: 'Recibida',
  anulada: 'Anulada',
}

export interface EntradaLinea {
  cantidad: number
  factor: number
  costo: number
  descuentoPct: number
  conIgv: boolean
  gravado: boolean
  /** Tasa del IGV en %, 18 por defecto. */
  tasaIgv?: number
}

export interface LineaCalculada {
  unidades: number
  valor: number
  igv: number
  importe: number
  costoUnitarioBase: number
}

const redondear = (n: number, decimales = 2): number => {
  const f = 10 ** decimales
  return Math.round((n + Number.EPSILON) * f) / f
}

export function calcularLinea(e: EntradaLinea): LineaCalculada {
  const cantidad = Math.max(0, Math.trunc(Number(e.cantidad) || 0))
  const factor = Math.max(1, Math.trunc(Number(e.factor) || 1))
  const costo = Math.max(0, Number(e.costo) || 0)
  const descuento = Math.min(100, Math.max(0, Number(e.descuentoPct) || 0))
  const tasa = e.gravado ? (e.tasaIgv ?? 18) / 100 : 0

  const unidades = cantidad * factor
  const neto = cantidad * costo * (1 - descuento / 100)

  let valor: number
  let importe: number
  if (e.conIgv) {
    importe = redondear(neto)
    valor = redondear(importe / (1 + tasa))
  } else {
    valor = redondear(neto)
    importe = redondear(valor * (1 + tasa))
  }

  return {
    unidades,
    valor,
    igv: redondear(importe - valor),
    importe,
    costoUnitarioBase: unidades > 0 ? redondear(importe / unidades, 4) : 0,
  }
}

export function totalesCompra(lineas: LineaCalculada[]): { subtotal: number; igv: number; total: number; unidades: number } {
  return lineas.reduce(
    (t, l) => ({
      subtotal: redondear(t.subtotal + l.valor),
      igv: redondear(t.igv + l.igv),
      total: redondear(t.total + l.importe),
      unidades: t.unidades + l.unidades,
    }),
    { subtotal: 0, igv: 0, total: 0, unidades: 0 },
  )
}

/**
 * Unidades que trae una caja según la ficha del producto (blísteres por caja
 * × unidades por blíster). Es solo la sugerencia inicial del factor.
 */
export function factorSugerido(p: { venta_fraccionada?: boolean | null; unidades_por_blister?: number | null; blisters_por_caja?: number | null }): number {
  if (!p.venta_fraccionada) return 1
  const n = (Number(p.unidades_por_blister) || 1) * (Number(p.blisters_por_caja) || 1)
  return n > 0 ? n : 1
}

export interface TotalesCabecera {
  lineas: number
  descuento: number
  neto: number
  percepcion: number
  flete: number
  total: number
}

/**
 * Descuento global, percepción y flete sobre la suma de las líneas.
 * Misma aritmética que CompraService::totalesCabecera():
 *   descuento = % de las líneas, o un monto (nunca más que las líneas)
 *   percepción = % del neto (las líneas menos el descuento)
 *   total = neto + percepción + flete
 */
export function totalesCabecera(
  lineas: number,
  tipo: TipoDescuento,
  valorDescuento: number,
  percepcionPct: number,
  flete: number,
): TotalesCabecera {
  const base = Math.max(0, Number(lineas) || 0)
  const valor = Math.max(0, Number(valorDescuento) || 0)
  const descuento = tipo === 'monto' ? Math.min(valor, base) : redondear(base * Math.min(100, valor) / 100)
  const neto = redondear(base - descuento)
  const percepcion = redondear(neto * Math.max(0, Number(percepcionPct) || 0) / 100)
  const f = redondear(Math.max(0, Number(flete) || 0))
  return { lineas: redondear(base), descuento: redondear(descuento), neto, percepcion, flete: f, total: redondear(neto + percepcion + f) }
}

/** Utilidad % del precio de venta sobre el costo por unidad; null sin costo. */
export function utilidadPct(costo: number, precio: number): number | null {
  const c = Number(costo) || 0
  const p = Number(precio) || 0
  if (c <= 0 || p <= 0) return null
  return redondear((p - c) / c * 100, 1)
}

/** Precio de venta que da la utilidad % pedida sobre el costo. */
export function precioPorUtilidad(costo: number, utilidad: number): number {
  return redondear((Number(costo) || 0) * (1 + (Number(utilidad) || 0) / 100))
}
