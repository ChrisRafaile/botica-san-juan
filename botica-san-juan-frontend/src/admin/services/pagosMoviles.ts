/**
 * Avisos reales de Yape y Plin que reenvía el celular de la botica
 * (GET /pos/pagos-moviles/recientes). El POS los ofrece al cobrar.
 */
import api from '@/services/api'

export type BilleteraMovil = 'yape' | 'plin'

export interface PagoMovilReciente {
  id: number
  billetera: BilleteraMovil
  monto: number
  remitente: string | null
  codigo_seguridad: string | null
  recibido_en: string | null
  segundos_transcurridos: number
}

export async function obtenerPagosMovilesRecientes(): Promise<PagoMovilReciente[]> {
  const { data } = await api.get<{ data: PagoMovilReciente[] }>('/pos/pagos-moviles/recientes', {
    /* Se consulta cada pocos segundos: un fallo de red no debe llenar la
       pantalla de avisos de error. */
    headers: { 'X-Silenciar-Aviso': '1' },
    timeout: 10_000,
  })
  return data.data
}

export async function descartarPagoMovil(id: number): Promise<void> {
  await api.post(`/pos/pagos-moviles/${id}/descartar`)
}

/** ¿El pago cubre exactamente el total? Medio céntimo de tolerancia. */
export function coincideConTotal(pago: Pick<PagoMovilReciente, 'monto'>, total: number): boolean {
  return total > 0 && Math.abs(pago.monto - total) < 0.005
}

/** «hace 40 s», «hace 3 min». */
export function haceCuanto(segundos: number): string {
  if (segundos < 60) return `hace ${Math.max(0, Math.round(segundos))} s`
  return `hace ${Math.floor(segundos / 60)} min`
}

export const ETIQUETA_BILLETERA: Record<BilleteraMovil, string> = {
  yape: 'Yape',
  plin: 'Plin',
}
