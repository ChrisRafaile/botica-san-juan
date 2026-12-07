/**
 * «hace 5 minutos», «hace 2 horas», «ayer»…
 * ---------------------------------------------------------------------------
 * Para avisos y notificaciones importa más cuánto hace que la hora exacta.
 * Se usa `Intl.RelativeTimeFormat` en español, que ya resuelve plurales y
 * casos como «ayer». Pasada una semana se muestra la fecha: «hace 23 días»
 * obliga a contar hacia atrás.
 */

const MINUTO = 60_000
const HORA = 60 * MINUTO
const DIA = 24 * HORA

export function tiempoRelativo(iso: string | null | undefined, ahora: number = Date.now()): string {
  if (!iso) return ''
  const instante = new Date(iso).getTime()
  if (Number.isNaN(instante)) return ''

  const diferencia = ahora - instante
  /* Un reloj del equipo algo adelantado no debe mostrar «dentro de 1 minuto». */
  if (diferencia < 45_000) return 'hace un momento'

  const rtf = new Intl.RelativeTimeFormat('es', { numeric: 'auto' })
  if (diferencia < HORA) return rtf.format(-Math.round(diferencia / MINUTO), 'minute')
  if (diferencia < DIA) return rtf.format(-Math.round(diferencia / HORA), 'hour')
  if (diferencia < 7 * DIA) return rtf.format(-Math.round(diferencia / DIA), 'day')

  return new Date(instante).toLocaleDateString('es-PE', { day: 'numeric', month: 'short', year: 'numeric' })
}
