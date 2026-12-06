/**
 * Ticket térmico de un comprobante ya emitido
 * (GET /facturacion/documentos/{id}/ticket).
 *
 * El servidor arma emisor, ítems, totales, QR, ancho del rollo y la cola de
 * impresión configurada; `imprimirComprobanteTermico` decide si va por
 * ESC/POS nativo (escritorio) o por el diálogo del navegador.
 */
import api from '@/services/api'
import { imprimirComprobanteTermico, type DatosTicketTermico } from '../utils/comprobante'

export async function obtenerDatosTicket(comprobanteId: number): Promise<DatosTicketTermico> {
  const { data } = await api.get<DatosTicketTermico>(`/facturacion/documentos/${comprobanteId}/ticket`)
  return data
}

export async function imprimirTicketDeComprobante(comprobanteId: number): Promise<'nativo' | 'navegador'> {
  return imprimirComprobanteTermico(await obtenerDatosTicket(comprobanteId))
}
