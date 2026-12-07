/**
 * Ticket térmico de un comprobante ya emitido
 * (GET /facturacion/documentos/{id}/ticket).
 *
 * El servidor arma emisor, ítems, totales, QR, ancho del rollo y la cola de
 * impresión configurada; `imprimirComprobanteTermico` decide si va por
 * ESC/POS nativo (escritorio) o por el diálogo del navegador.
 */
import api from '@/services/api'
import type { ViaImpresion } from '@/services/impresionNativa'
import { imprimirComprobanteTermico, type DatosTicketTermico } from '../utils/comprobante'

export async function obtenerDatosTicket(comprobanteId: number): Promise<DatosTicketTermico> {
  const { data } = await api.get<DatosTicketTermico>(`/facturacion/documentos/${comprobanteId}/ticket`)
  return data
}

export async function imprimirTicketDeComprobante(
  comprobanteId: number,
  // eslint-disable-next-line no-unused-vars
  opciones?: { alUsarRespaldo?: (motivo: string) => void },
): Promise<ViaImpresion> {
  return imprimirComprobanteTermico(await obtenerDatosTicket(comprobanteId), opciones)
}

/** Ticket térmico de una nota de venta (GET /pos/ventas/{id}/nota-venta/ticket). Sin QR. */
export async function obtenerDatosTicketNotaVenta(pedidoId: number): Promise<DatosTicketTermico> {
  const { data } = await api.get<DatosTicketTermico>(`/pos/ventas/${pedidoId}/nota-venta/ticket`)
  return data
}

export async function imprimirTicketDeNotaVenta(
  pedidoId: number,
  // eslint-disable-next-line no-unused-vars
  opciones?: { alUsarRespaldo?: (motivo: string) => void },
): Promise<ViaImpresion> {
  return imprimirComprobanteTermico(await obtenerDatosTicketNotaVenta(pedidoId), opciones)
}
