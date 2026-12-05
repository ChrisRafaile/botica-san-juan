/**
 * QR de cobro de Yape y Plin de la botica (GET/POST /configuracion/medios-qr).
 * Configuración los edita; el POS los muestra al cobrar con esos medios.
 */
import api from '@/services/api'

export type MedioQr = 'yape' | 'plin'

export interface DatosMedioQr {
  /** Ruta o URL pública (R2/S3) de la imagen del QR. */
  imagen: string | null
  numero: string | null
  titular: string | null
}

export type MediosQr = Record<MedioQr, DatosMedioQr>

export const MEDIOS_QR: { valor: MedioQr; etiqueta: string }[] = [
  { valor: 'yape', etiqueta: 'Yape' },
  { valor: 'plin', etiqueta: 'Plin' },
]

export async function obtenerMediosQr(): Promise<MediosQr> {
  const { data } = await api.get<MediosQr>('/configuracion/medios-qr')
  return data
}

export async function guardarMedioQr(
  medio: MedioQr,
  cambios: { numero?: string; titular?: string; imagen?: File | null; quitarImagen?: boolean },
): Promise<MediosQr> {
  const datos = new FormData()
  if (cambios.numero !== undefined) datos.append('numero', cambios.numero)
  if (cambios.titular !== undefined) datos.append('titular', cambios.titular)
  if (cambios.imagen) datos.append('imagen', cambios.imagen)
  else if (cambios.quitarImagen) datos.append('quitar_imagen', '1')
  const { data } = await api.post<MediosQr>(`/configuracion/medios-qr/${medio}`, datos)
  return data
}

export interface CobroConQr {
  medio: MedioQr
  etiqueta: string
  monto: number
  imagen: string | null
  numero: string
  titular: string
}

const esMedioQr = (medio: string): medio is MedioQr => medio === 'yape' || medio === 'plin'

/**
 * Qué QR enseñar en el cobro y por cuánto: el medio principal por su parte y,
 * si el cliente divide el pago, el segundo por el resto. Solo Yape y Plin.
 */
export function cobrosConQr(
  pago: { medio: string; monto: number; segundoMedio?: string | null; montoSegundo?: number },
  medios: MediosQr | null,
): CobroConQr[] {
  const partes: { medio: MedioQr; monto: number }[] = []
  if (esMedioQr(pago.medio)) partes.push({ medio: pago.medio, monto: pago.monto })
  if (pago.segundoMedio && esMedioQr(pago.segundoMedio) && (pago.montoSegundo ?? 0) > 0) {
    partes.push({ medio: pago.segundoMedio, monto: pago.montoSegundo ?? 0 })
  }
  return partes.map(({ medio, monto }) => ({
    medio,
    etiqueta: MEDIOS_QR.find(m => m.valor === medio)?.etiqueta ?? medio,
    monto: Math.round(monto * 100) / 100,
    imagen: medios?.[medio].imagen ?? null,
    numero: medios?.[medio].numero ?? '',
    titular: medios?.[medio].titular ?? '',
  }))
}
