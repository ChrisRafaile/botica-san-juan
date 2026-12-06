/**
 * Ticket térmico de cierre de caja.
 *
 * Es el equivalente del `cierre-1.FRX` del sistema anterior: turno y cajero,
 * rango de comprobantes emitidos por serie, valor de venta, IGV y total,
 * cobro por medio de pago y arqueo del efectivo. Sale por el mismo camino que
 * el comprobante: ESC/POS en la app de escritorio y `window.print()` en el
 * navegador.
 */
import {
  COLUMNAS_TICKET,
  EMISOR_OFICIAL_TICKET,
  ESPECIFICACIONES_TICKET,
  filaDosColumnas,
  partirTexto,
  type AnchoTicketTermico,
} from './comprobante'
import {
  imprimirTicketTermico,
  type ViaImpresion,
  type LineaTicket,
  type TicketTermico,
} from '@/services/impresionNativa'

export interface DatosCierreCaja {
  sesion: {
    id: number
    estado: 'abierta' | 'cerrada' | string
    cajero: string | null
    abierta_en: string | null
    cerrada_en: string | null
  }
  ventas: {
    cantidad: number
    gravada: number
    exonerada: number
    inafecta: number
    igv: number
    total: number
    anuladas: number
    total_anuladas: number
  }
  comprobantes: {
    tipo: string
    serie: string
    desde: string
    hasta: string
    cantidad: number
    total: number
  }[]
  medios: { medio: string; etiqueta: string; ventas: number; monto: number }[]
  arqueo: {
    monto_inicial: number
    ventas_efectivo: number
    ingresos: number
    egresos: number
    monto_esperado: number
    monto_contado: number | null
    diferencia: number | null
  }
  emisor: {
    ruc: string
    razon_social: string
    nombre_comercial: string
    direccion?: string
    telefono?: string
  }
  ancho_ticket?: AnchoTicketTermico | string
  impresora_termica?: string | null
  generado_en?: string
}

const DENOMINACION: Record<string, string> = {
  boleta: 'Boletas',
  factura: 'Facturas',
  nota_credito: 'Notas de crédito',
}

function soles(valor: number | null | undefined): string {
  return `S/ ${Number(valor ?? 0).toFixed(2)}`
}

/** Fecha y hora en Lima, en el formato corto del mostrador. */
export function fechaHoraCierre(iso: string | null | undefined): string {
  if (!iso) return '—'
  const fecha = new Date(iso)
  if (Number.isNaN(fecha.getTime())) return '—'
  return fecha.toLocaleString('es-PE', {
    timeZone: 'America/Lima',
    day: '2-digit', month: '2-digit', year: 'numeric',
    hour: '2-digit', minute: '2-digit', hour12: false,
  })
}

function resolverAncho(ancho?: string): AnchoTicketTermico {
  return ancho === '58mm' ? '58mm' : '80mm'
}

/**
 * Las secciones del cierre como pares etiqueta/valor. Las comparten el
 * ESC/POS y el HTML, para que los dos digan exactamente lo mismo.
 */
type Fila = { izq: string; der?: string; negrita?: boolean } | 'separador' | { titulo: string }

export function filasCierre(datos: DatosCierreCaja): Fila[] {
  const filas: Fila[] = [
    { titulo: datos.sesion.estado === 'cerrada' ? 'CIERRE DE CAJA' : 'CORTE DE CAJA (TURNO ABIERTO)' },
    { izq: 'Turno N°:', der: String(datos.sesion.id) },
    { izq: 'Cajero:', der: datos.sesion.cajero ?? '—' },
    { izq: 'Apertura:', der: fechaHoraCierre(datos.sesion.abierta_en) },
    { izq: 'Cierre:', der: datos.sesion.cerrada_en ? fechaHoraCierre(datos.sesion.cerrada_en) : 'En curso' },
    'separador',
    { titulo: 'COMPROBANTES EMITIDOS' },
  ]

  if (!datos.comprobantes.length) filas.push({ izq: 'Sin comprobantes en el turno' })
  for (const c of datos.comprobantes) {
    filas.push(
      { izq: `${DENOMINACION[c.tipo] ?? c.tipo} ${c.serie}`, der: `${c.cantidad} doc.`, negrita: true },
      { izq: '  Del:', der: c.desde },
      { izq: '  Al:', der: c.hasta },
      { izq: '  Total:', der: soles(c.total) },
    )
  }

  const valorVenta = datos.ventas.gravada + datos.ventas.exonerada + datos.ventas.inafecta
  filas.push(
    'separador',
    { titulo: 'RESUMEN DE VENTAS' },
    { izq: 'N° de ventas:', der: String(datos.ventas.cantidad) },
    { izq: 'Valor de venta:', der: soles(valorVenta) },
  )
  if (datos.ventas.exonerada > 0) filas.push({ izq: '  Exonerado:', der: soles(datos.ventas.exonerada) })
  if (datos.ventas.inafecta > 0) filas.push({ izq: '  Inafecto:', der: soles(datos.ventas.inafecta) })
  filas.push(
    { izq: 'I.G.V.:', der: soles(datos.ventas.igv) },
    { izq: 'TOTAL VENTAS:', der: soles(datos.ventas.total), negrita: true },
  )
  if (datos.ventas.anuladas > 0) {
    filas.push({ izq: `Anuladas (${datos.ventas.anuladas}):`, der: soles(datos.ventas.total_anuladas) })
  }

  filas.push('separador', { titulo: 'COBRANZA POR MEDIO DE PAGO' })
  for (const m of datos.medios) filas.push({ izq: `${m.etiqueta}:`, der: soles(m.monto) })
  const cobrado = datos.medios.reduce((s, m) => s + Number(m.monto || 0), 0)
  filas.push({ izq: 'TOTAL COBRADO:', der: soles(cobrado), negrita: true })

  filas.push(
    'separador',
    { titulo: 'ARQUEO DE EFECTIVO' },
    { izq: 'Monto inicial:', der: soles(datos.arqueo.monto_inicial) },
    { izq: 'Ventas en efectivo:', der: soles(datos.arqueo.ventas_efectivo) },
    { izq: 'Ingresos:', der: soles(datos.arqueo.ingresos) },
    { izq: 'Egresos:', der: soles(-datos.arqueo.egresos) },
    { izq: 'Esperado en gaveta:', der: soles(datos.arqueo.monto_esperado), negrita: true },
  )
  if (datos.arqueo.monto_contado !== null) {
    filas.push({ izq: 'Contado:', der: soles(datos.arqueo.monto_contado) })
    const dif = datos.arqueo.diferencia ?? 0
    filas.push({ izq: 'Diferencia:', der: dif === 0 ? 'Cuadra' : `${dif > 0 ? '+' : ''}${soles(dif)}`, negrita: true })
  }
  return filas
}

function emisorDe(datos: DatosCierreCaja) {
  return {
    nombre: (datos.emisor.nombre_comercial || EMISOR_OFICIAL_TICKET.nombre_comercial).trim(),
    ruc: (datos.emisor.ruc || EMISOR_OFICIAL_TICKET.ruc).trim(),
    direccion: (datos.emisor.direccion ?? '').trim(),
    telefono: (datos.emisor.telefono ?? '').trim(),
  }
}

/** El cierre en el contrato ESC/POS de Rust (sin QR). */
export function ticketCierreNativo(datos: DatosCierreCaja, opciones?: { ancho?: AnchoTicketTermico }): TicketTermico {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const columnas = COLUMNAS_TICKET[ancho]
  const centro = { alineacion: 'centro' as const }
  const emisor = emisorDe(datos)

  const texto = (valor: string, extra: Omit<LineaTicket, 'texto'> = {}): LineaTicket[] =>
    partirTexto(valor, columnas).map((t) => ({ texto: t, ...extra }))

  const lineas: LineaTicket[] = [
    ...partirTexto(emisor.nombre.toUpperCase(), Math.floor(columnas / 2))
      .map((t) => ({ texto: t, ...centro, negrita: true, doble: true })),
    ...texto(`RUC ${emisor.ruc}`, centro),
  ]
  if (emisor.direccion) lineas.push(...texto(emisor.direccion, centro))
  if (emisor.telefono) lineas.push(...texto(`Tel: ${emisor.telefono}`, centro))
  lineas.push({ texto: '='.repeat(columnas) })

  for (const fila of filasCierre(datos)) {
    if (fila === 'separador') lineas.push({ texto: '-'.repeat(columnas) })
    else if ('titulo' in fila) lineas.push(...texto(fila.titulo, { ...centro, negrita: true }))
    else if (fila.der === undefined) lineas.push(...texto(fila.izq))
    else lineas.push(...filaDosColumnas(fila.izq, fila.der, columnas).map((t) => ({ texto: t, negrita: fila.negrita })))
  }

  const pie: LineaTicket[] = [
    { texto: '' },
    ...texto(`Impreso: ${fechaHoraCierre(datos.generado_en ?? new Date().toISOString())}`, centro),
    { texto: '' },
    ...texto('______________________', centro),
    ...texto('Firma del cajero', centro),
  ]

  return { ancho, columnas, lineas, qr: null, pie, cortar: true }
}

function escaparHtml(texto: unknown): string {
  return String(texto ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;')
}

/** El cierre como HTML térmico para `window.print()`. */
export function htmlTicketCierre(datos: DatosCierreCaja, opciones?: { ancho?: AnchoTicketTermico }): string {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const spec = ESPECIFICACIONES_TICKET[ancho]
  const emisor = emisorDe(datos)

  const cuerpo = filasCierre(datos).map((fila) => {
    if (fila === 'separador') return '<div class="sep"></div>'
    if ('titulo' in fila) return `<div class="titulo">${escaparHtml(fila.titulo)}</div>`
    if (fila.der === undefined) return `<div>${escaparHtml(fila.izq)}</div>`
    return `<div class="fila${fila.negrita ? ' negrita' : ''}"><span>${escaparHtml(fila.izq)}</span><span>${escaparHtml(fila.der)}</span></div>`
  }).join('\n')

  return `<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8" />
  <title>Cierre de caja #${escaparHtml(datos.sesion.id)} · ${escaparHtml(emisor.nombre)}</title>
  <style>
    @page { size: ${spec.papelMm}mm auto; margin: 0; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; background: #fff; color: #000; font-family: "Courier New", Courier, monospace; font-size: ${spec.fuentePt}pt; line-height: 1.25; }
    .ticket { width: ${spec.imprimibleMm}mm; margin: 0 auto; padding: 2mm 0; }
    .centro { text-align: center; }
    .nombre { font-size: ${spec.fuentePt + 2}pt; font-weight: 700; text-transform: uppercase; }
    .titulo { text-align: center; font-weight: 700; margin: 3px 0; }
    .fila { display: flex; justify-content: space-between; gap: 6px; }
    .negrita { font-weight: 700; }
    .sep { border-top: 1px dashed #000; margin: 5px 0; }
    .pie { text-align: center; margin-top: 8px; font-size: ${spec.fuentePt - 1}pt; }
    .firma { margin: 18px auto 0; width: 60%; border-top: 1px solid #000; padding-top: 2px; }
  </style>
</head>
<body>
  <article class="ticket" data-ancho="${ancho}">
    <header class="centro">
      <div class="nombre">${escaparHtml(emisor.nombre)}</div>
      <div>RUC ${escaparHtml(emisor.ruc)}</div>
      ${emisor.direccion ? `<div>${escaparHtml(emisor.direccion)}</div>` : ''}
      ${emisor.telefono ? `<div>Tel: ${escaparHtml(emisor.telefono)}</div>` : ''}
    </header>
    <div class="sep"></div>
    ${cuerpo}
    <footer class="pie">
      <div>Impreso: ${escaparHtml(fechaHoraCierre(datos.generado_en ?? new Date().toISOString()))}</div>
      <div class="firma">Firma del cajero</div>
    </footer>
  </article>
</body>
</html>`
}

/** Imprime el cierre por la cola configurada (Tauri) o con el diálogo del navegador. */
export async function imprimirCierreTermico(
  datos: DatosCierreCaja,
  // eslint-disable-next-line no-unused-vars
  opciones?: { ancho?: AnchoTicketTermico; impresora?: string | null; alUsarRespaldo?: (motivo: string) => void },
): Promise<ViaImpresion> {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const impresora = opciones?.impresora?.trim() || datos.impresora_termica?.trim() || null
  // También en escritorio: es el respaldo si la ticketera no está en este equipo.
  const html = htmlTicketCierre(datos, { ancho })
  return imprimirTicketTermico(ticketCierreNativo(datos, { ancho }), {
    impresora, html, alUsarRespaldo: opciones?.alUsarRespaldo,
  })
}
