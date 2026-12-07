/**
 * Reglas de SUNAT para elegir comprobante en el mostrador.
 *
 * Son las mismas que aplica el servidor (ComprobanteService::resolverTipo),
 * que responde 422 y no registra la venta si no se cumplen. Se repiten aquí
 * solo para avisar antes de cobrar, no para sustituir esa comprobación.
 */
import type { TipoComprobante } from '@/offline/tipos'
import {
  esEscritorio,
  imprimirTicketTermico,
  type ViaImpresion,
  type LineaTicket,
  type TicketTermico,
} from '@/services/impresionNativa'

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
  /* La nota de venta no es comprobante de pago: no tiene reglas de SUNAT. */
  if (d.tipo === 'nota_venta') return null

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

/* ------------------------------------------------------------------------
 * Plantilla de ticket térmico (80 mm · 72.1 mm POS-80C y 58 mm · 48 mm)
 *
 * Consume el JSON que devuelve GET /facturacion/documentos/{id}/ticket y
 * genera HTML autónomo listo para impresión térmica, con encabezado real de
 * Boticas San Juan y código QR SUNAT centrado y nítido (pixelated / crisp).
 * --------------------------------------------------------------------- */

export type AnchoTicketTermico = '80mm' | '58mm'

export interface EspecificacionTicket {
  papelMm: number
  /** Área útil de cabezal térmico (72.1 mm para POS-80C de 80 mm; 48 mm para 58 mm). */
  imprimibleMm: number
  qrMm: number
  qrPx: number
  fuentePt: number
}

export const ESPECIFICACIONES_TICKET: Record<AnchoTicketTermico, EspecificacionTicket> = {
  '80mm': {
    papelMm: 80,
    imprimibleMm: 72.1,
    qrMm: 34,
    qrPx: 260,
    fuentePt: 9,
  },
  '58mm': {
    papelMm: 58,
    imprimibleMm: 48,
    qrMm: 28,
    qrPx: 220,
    fuentePt: 8,
  },
}

/** Datos oficiales por defecto cuando algún campo del emisor llega vacío. */
export const EMISOR_OFICIAL_TICKET = {
  ruc: '10075148297',
  razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
  nombre_comercial: 'BOTICAS SAN JUAN',
  lema: 'Venta de Productos Farmacéuticos y de Tocador de Calidad y Garantía',
} as const

/** Datos del emisor que pueden ir en el encabezado de cualquier ticket. */
export interface EmisorEncabezado {
  ruc?: string
  razon_social?: string
  nombre_comercial?: string
  direccion?: string
  telefono?: string
  email?: string
  horario?: string
  lema?: string
}

/** Una línea del encabezado; `tipo` decide el estilo en papel. */
export interface LineaEncabezado {
  texto: string
  tipo: 'nombre' | 'lema' | 'razon' | 'meta' | 'ruc'
}

/**
 * Encabezado del ticket en el orden del sistema anterior (SYSVGES):
 * nombre comercial, lema, razón social, dirección, teléfono y correo en una
 * línea, y el R.U.C. al final. Lo comparten el comprobante, la nota de venta
 * y el cierre de caja, en HTML y en ESC/POS, para que todos los papeles digan
 * lo mismo.
 */
export function encabezadoEmisor(emisor: EmisorEncabezado): LineaEncabezado[] {
  const limpio = (v?: string | null) => (v ?? '').trim()
  const lineas: LineaEncabezado[] = [
    { texto: limpio(emisor.nombre_comercial) || EMISOR_OFICIAL_TICKET.nombre_comercial, tipo: 'nombre' },
    { texto: limpio(emisor.lema) || EMISOR_OFICIAL_TICKET.lema, tipo: 'lema' },
    { texto: limpio(emisor.razon_social) || EMISOR_OFICIAL_TICKET.razon_social, tipo: 'razon' },
  ]
  const direccion = limpio(emisor.direccion)
  if (direccion) lineas.push({ texto: direccion, tipo: 'meta' })
  const contacto = [
    limpio(emisor.telefono) && `Telefono: ${limpio(emisor.telefono)}`,
    limpio(emisor.email) && `Correo: ${limpio(emisor.email)}`,
  ].filter(Boolean).join(' ')
  if (contacto) lineas.push({ texto: contacto, tipo: 'meta' })
  lineas.push({ texto: `R.U.C.: ${limpio(emisor.ruc) || EMISOR_OFICIAL_TICKET.ruc}`, tipo: 'ruc' })
  const horario = limpio(emisor.horario)
  if (horario) lineas.push({ texto: horario, tipo: 'meta' })
  return lineas
}

/** El encabezado en HTML, con las clases que estilan cada ticket. */
export function htmlEncabezadoEmisor(emisor: EmisorEncabezado): string {
  const clase: Record<LineaEncabezado['tipo'], string> = {
    nombre: 'nombre-comercial',
    lema: 'lema',
    razon: 'razon-social',
    meta: 'meta',
    ruc: 'ruc',
  }
  return encabezadoEmisor(emisor)
    .map((l) => `<div class="${clase[l.tipo]}">${escaparHtml(l.texto)}</div>`)
    .join('\n      ')
}

/** El encabezado en líneas ESC/POS: el nombre a doble ancho, razón y R.U.C. en negrita. */
export function lineasEncabezadoNativo(emisor: EmisorEncabezado, columnas: number): LineaTicket[] {
  const centro = { alineacion: 'centro' as const }
  return encabezadoEmisor(emisor).flatMap((l) => {
    if (l.tipo === 'nombre') {
      // A doble ancho caben la mitad de columnas.
      return partirTexto(l.texto.toUpperCase(), Math.floor(columnas / 2))
        .map((t) => ({ texto: t, ...centro, negrita: true, doble: true }))
    }
    const negrita = l.tipo === 'razon' || l.tipo === 'ruc'
    return partirTexto(l.tipo === 'razon' ? l.texto.toUpperCase() : l.texto, columnas)
      .map((t) => ({ texto: t, ...centro, ...(negrita ? { negrita: true } : {}) }))
  })
}

/** Un cobro de la venta. En efectivo trae lo recibido y el vuelto. */
export interface PagoTicket {
  medio: string
  etiqueta: string
  monto: number
  recibido?: number | null
  vuelto?: number | null
}

export interface DatosTicketTermico {
  emisor: {
    ruc: string
    razon_social: string
    nombre_comercial: string
    direccion?: string
    telefono?: string
    email?: string
    horario?: string
    /** Lema del encabezado; si el servidor no lo manda, el oficial. */
    lema?: string
  }
  comprobante: {
    denominacion: string
    serie: string
    numero: string
    identificador: string
    fecha_emision: string
    hora_emision?: string
    medio_pago?: string
  }
  cliente: {
    tipo_documento?: string
    etiqueta_documento: string
    numero_documento: string
    nombre: string
  }
  items: {
    /** Código de barras o, si no tiene, el interno. */
    codigo?: string | null
    descripcion: string
    cantidad: number
    unidad?: string
    precio_unitario: number
    importe: number
  }[]
  totales: {
    gravada: number
    exonerada: number
    inafecta: number
    igv: number
    porcentaje_igv: number
    total: number
  }
  importe_en_letras: string
  /** Nulo en la nota de venta: no se consulta en la SUNAT. */
  qr: {
    campos: CamposQrSunat
    cadena?: string
  } | null
  leyenda?: string | null
  consulta?: string | null
  /** Quien cobró (venta de mostrador). */
  cajero?: string | null
  pagos?: PagoTicket[]
  ancho_ticket?: AnchoTicketTermico
  impresora_termica?: string
}

/** Unidades vendidas: lo que el sistema anterior imprimía como «Items». */
export function totalItemsTicket(datos: Pick<DatosTicketTermico, 'items'>): number {
  return datos.items.reduce((suma, item) => suma + (Number(item.cantidad) || 0), 0)
}

/** Recibido y vuelto de los pagos en efectivo que los registran. */
export function lineasEfectivo(datos: Pick<DatosTicketTermico, 'pagos'>): { recibido: number; vuelto: number } | null {
  const efectivo = (datos.pagos ?? []).filter((p) => p.medio === 'efectivo' && p.recibido != null)
  if (!efectivo.length) return null
  return {
    recibido: efectivo.reduce((s, p) => s + Number(p.recibido ?? 0), 0),
    vuelto: efectivo.reduce((s, p) => s + Number(p.vuelto ?? 0), 0),
  }
}

function escaparHtml(texto: unknown): string {
  return String(texto ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;')
}

function resolverAncho(ancho?: string): AnchoTicketTermico {
  return ancho === '58mm' ? '58mm' : '80mm'
}

/**
 * Construye el HTML completo de impresión térmica para 80 mm (72.1 mm POS-80C)
 * o 58 mm (48 mm) con el QR SUNAT centrado y nítido.
 */
export function htmlTicketTermico(
  datos: DatosTicketTermico,
  qrDataUrl: string | null,
  opciones?: { ancho?: AnchoTicketTermico },
): string {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const spec = ESPECIFICACIONES_TICKET[ancho]

  const efectivo = lineasEfectivo(datos)

  const filasItems = datos.items
    .map((item) => {
      const unidad = item.unidad ? ` (${escaparHtml(item.unidad)})` : ''
      const codigo = item.codigo ? `<span class="codigo">${escaparHtml(item.codigo)}</span> ` : ''
      return `<tr>
        <td class="col-desc">${codigo}${escaparHtml(item.descripcion)}${unidad}</td>
        <td class="col-num">${escaparHtml(item.cantidad)}</td>
        <td class="col-num">${importe(item.precio_unitario)}</td>
        <td class="col-num">${importe(item.importe)}</td>
      </tr>`
    })
    .join('')

  const lineasTotales = [
    datos.totales.gravada > 0
      ? `<div class="fila-total"><span>OP. GRAVADA</span><span>S/ ${importe(datos.totales.gravada)}</span></div>`
      : '',
    datos.totales.exonerada > 0
      ? `<div class="fila-total"><span>OP. EXONERADA</span><span>S/ ${importe(datos.totales.exonerada)}</span></div>`
      : '',
    datos.totales.inafecta > 0
      ? `<div class="fila-total"><span>OP. INAFECTA</span><span>S/ ${importe(datos.totales.inafecta)}</span></div>`
      : '',
    `<div class="fila-total"><span>IGV (${escaparHtml(datos.totales.porcentaje_igv)}%)</span><span>S/ ${importe(datos.totales.igv)}</span></div>`,
    `<div class="fila-total total-final"><span>TOTAL</span><span>S/ ${importe(datos.totales.total)}</span></div>`,
    efectivo
      ? `<div class="fila-total"><span>Recibido</span><span>S/ ${importe(efectivo.recibido)}</span></div>
         <div class="fila-total"><span>Vuelto</span><span>S/ ${importe(efectivo.vuelto)}</span></div>`
      : '',
  ]
    .filter(Boolean)
    .join('')

  const fechaHora = [datos.comprobante.fecha_emision, datos.comprobante.hora_emision]
    .filter(Boolean)
    .join(' ')

  return `<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8" />
  <title>${escaparHtml(datos.comprobante.identificador)} · ${escaparHtml(encabezadoEmisor(datos.emisor)[0]?.texto ?? '')}</title>
  <style>
    @page {
      size: ${spec.papelMm}mm auto;
      margin: 0;
    }
    * {
      box-sizing: border-box;
    }
    html, body {
      margin: 0;
      padding: 0;
      background: #ffffff;
      color: #000000;
      font-family: "Courier New", Courier, monospace;
      font-size: ${spec.fuentePt}pt;
      line-height: 1.25;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    .ticket {
      width: ${spec.imprimibleMm}mm;
      max-width: ${spec.imprimibleMm}mm;
      margin: 0 auto;
      padding: 2mm 0;
    }
    .centro { text-align: center; }
    .negrita { font-weight: 700; }
    .nombre-comercial { font-size: ${spec.fuentePt + 2}pt; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; }
    .razon-social { font-size: ${spec.fuentePt - 0.5}pt; font-weight: 700; text-transform: uppercase; margin-top: 1px; }
    .ruc { font-weight: 700; margin-top: 2px; }
    .meta { font-size: ${spec.fuentePt - 1}pt; margin-top: 1px; }
    .separador { border-top: 1px dashed #000000; margin: 5px 0; }
    .recuadro-doc { border-top: 1px dashed #000000; border-bottom: 1px dashed #000000; padding: 4px 0; margin: 5px 0; text-align: center; }
    .recuadro-doc .denom { font-weight: 700; text-transform: uppercase; }
    .recuadro-doc .serie { font-size: ${spec.fuentePt + 1}pt; font-weight: 700; margin-top: 1px; }
    .datos-fila { display: flex; justify-content: space-between; gap: 6px; font-size: ${spec.fuentePt - 0.5}pt; }
    table.items { width: 100%; border-collapse: collapse; margin-top: 4px; font-size: ${spec.fuentePt - 0.8}pt; }
    table.items th { border-bottom: 1px dashed #000000; padding: 2px 0; text-align: left; font-weight: 700; }
    table.items th.col-num, table.items td.col-num { text-align: right; white-space: nowrap; padding-left: 3px; }
    table.items td { padding: 2px 0; vertical-align: top; }
    table.items td.col-desc { word-break: break-word; }
    .totales { margin-top: 4px; }
    .fila-total { display: flex; justify-content: space-between; font-size: ${spec.fuentePt - 0.5}pt; }
    .total-final { font-size: ${spec.fuentePt + 1}pt; font-weight: 700; margin-top: 2px; padding-top: 2px; border-top: 1px dashed #000000; }
    .letras { margin-top: 4px; font-size: ${spec.fuentePt - 1}pt; text-transform: uppercase; }
    .bloque-qr { text-align: center; margin: 7px 0 4px; }
    .qr-sunat {
      display: block;
      margin: 0 auto;
      width: ${spec.qrMm}mm;
      height: ${spec.qrMm}mm;
      image-rendering: pixelated;
      image-rendering: crisp-edges;
    }
    .lema { font-size: ${spec.fuentePt - 1.5}pt; font-style: italic; margin-top: 2px; }
    .codigo { font-size: ${spec.fuentePt - 1.5}pt; }
    .pie { text-align: center; font-size: ${spec.fuentePt - 1.2}pt; margin-top: 4px; }
  </style>
</head>
<body>
  <article class="ticket" data-ancho="${ancho}" data-imprimible-mm="${spec.imprimibleMm}">
    <header class="centro">
      ${htmlEncabezadoEmisor(datos.emisor)}
    </header>

    <section class="recuadro-doc">
      <div class="denom">${escaparHtml(datos.comprobante.denominacion)}</div>
      <div class="serie">${escaparHtml(datos.comprobante.identificador)}</div>
    </section>

    <section>
      <div class="datos-fila"><span>Fecha:</span><span>${escaparHtml(fechaHora)}</span></div>
      ${datos.comprobante.medio_pago ? `<div class="datos-fila"><span>Pago:</span><span>${escaparHtml(datos.comprobante.medio_pago)}</span></div>` : ''}
      <div class="datos-fila"><span>Cliente:</span><span>${escaparHtml(datos.cliente.nombre)}</span></div>
      <div class="datos-fila"><span>${escaparHtml(datos.cliente.etiqueta_documento)}:</span><span>${escaparHtml(datos.cliente.numero_documento)}</span></div>
      ${datos.cajero ? `<div class="datos-fila"><span>Cajero:</span><span>${escaparHtml(datos.cajero)}</span></div>` : ''}
    </section>

    <div class="separador"></div>

    <table class="items">
      <thead>
        <tr>
          <th>Descripción</th>
          <th class="col-num">Cant</th>
          <th class="col-num">P.U.</th>
          <th class="col-num">Imp</th>
        </tr>
      </thead>
      <tbody>${filasItems}</tbody>
    </table>
    <div class="datos-fila"><span>Items:</span><span>${escaparHtml(totalItemsTicket(datos))}</span></div>

    <div class="separador"></div>

    <section class="totales">
      ${lineasTotales}
      <div class="letras">${escaparHtml(datos.importe_en_letras)}</div>
    </section>

    ${qrDataUrl ? `<section class="bloque-qr">
      <img class="qr-sunat" src="${escaparHtml(qrDataUrl)}" alt="Código QR SUNAT ${escaparHtml(datos.comprobante.identificador)}" />
    </section>` : ''}

    <footer class="pie">
      ${datos.leyenda ? `<div>${escaparHtml(datos.leyenda)}</div>` : ''}
      ${datos.consulta ? `<div>${escaparHtml(datos.consulta)}</div>` : ''}
      <div class="negrita" style="margin-top:3px;">¡Gracias por su preferencia!</div>
    </footer>
  </article>
</body>
</html>`
}

/**
 * Genera el QR SUNAT localmente en alta nitidez y compone el HTML listo para
 * impresión térmica en 80 mm (72.1 mm POS-80C) o 58 mm.
 */
export async function renderizarTicketTermico(
  datos: DatosTicketTermico,
  opciones?: { ancho?: AnchoTicketTermico },
): Promise<string> {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const spec = ESPECIFICACIONES_TICKET[ancho]
  const qrUrl = datos.qr ? await qrSunatDataUrl(datos.qr.campos, spec.qrPx) : null

  return htmlTicketTermico(datos, qrUrl, { ancho })
}

/* -----------------------------------------------------------------------
 * Ticket térmico en ESC/POS (app de escritorio)
 *
 * El mismo `DatosTicketTermico` que alimenta el HTML se traduce aquí a las
 * líneas de texto que Rust manda a la ticketera. El corte de líneas se hace
 * en TypeScript porque Rust no vuelve a partir el texto (ver
 * `src-tauri/src/impresion/escpos.rs`).
 * --------------------------------------------------------------------- */

/** Caracteres por línea con la fuente A: 576 puntos / 12 y 384 / 12. */
export const COLUMNAS_TICKET: Record<AnchoTicketTermico, number> = {
  '80mm': 48,
  '58mm': 32,
}

/** Parte un texto en líneas de `columnas` sin cortar palabras que quepan. */
export function partirTexto(texto: string, columnas: number): string[] {
  const palabras = String(texto ?? '').replace(/\s+/g, ' ').trim().split(' ').filter(Boolean)
  const lineas: string[] = []
  let actual = ''

  for (let palabra of palabras) {
    while (palabra.length > columnas) {
      if (actual) {
        lineas.push(actual)
        actual = ''
      }
      lineas.push(palabra.slice(0, columnas))
      palabra = palabra.slice(columnas)
    }
    if (!palabra) continue
    if (!actual) actual = palabra
    else if (actual.length + 1 + palabra.length <= columnas) actual += ` ${palabra}`
    else {
      lineas.push(actual)
      actual = palabra
    }
  }
  if (actual) lineas.push(actual)
  return lineas.length ? lineas : ['']
}

/**
 * Etiqueta a la izquierda y valor pegado a la derecha. Si no caben juntos, la
 * etiqueta ocupa sus propias líneas y el valor va solo, alineado a la derecha.
 */
export function filaDosColumnas(izquierda: string, derecha: string, columnas: number): string[] {
  const izq = izquierda.trim()
  const der = derecha.trim()
  if (izq.length + 1 + der.length <= columnas) {
    return [izq + ' '.repeat(columnas - izq.length - der.length) + der]
  }
  return [...partirTexto(izq, columnas), der.padStart(columnas).slice(-columnas)]
}

/** Traduce los datos del ticket al contrato `TicketTermico` de Rust. */
export function ticketTermicoNativo(
  datos: DatosTicketTermico,
  opciones?: { ancho?: AnchoTicketTermico },
): TicketTermico {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const columnas = COLUMNAS_TICKET[ancho]
  const separador: LineaTicket = { texto: '-'.repeat(columnas) }

  const texto = (valor: string, extra: Omit<LineaTicket, 'texto'> = {}): LineaTicket[] =>
    partirTexto(valor, columnas).map((t) => ({ texto: t, ...extra }))
  const fila = (izq: string, der: string, extra: Omit<LineaTicket, 'texto'> = {}): LineaTicket[] =>
    filaDosColumnas(izq, der, columnas).map((t) => ({ texto: t, ...extra }))

  const centro = { alineacion: 'centro' as const }
  const lineas: LineaTicket[] = lineasEncabezadoNativo(datos.emisor, columnas)

  lineas.push(
    separador,
    ...texto(datos.comprobante.denominacion.toUpperCase(), { ...centro, negrita: true }),
    ...texto(datos.comprobante.identificador, { ...centro, negrita: true }),
    separador,
  )

  const fechaHora = [datos.comprobante.fecha_emision, datos.comprobante.hora_emision].filter(Boolean).join(' ')
  lineas.push(...fila('Fecha:', fechaHora))
  if (datos.comprobante.medio_pago) lineas.push(...fila('Pago:', datos.comprobante.medio_pago))
  lineas.push(...texto(`Cliente: ${datos.cliente.nombre}`))
  lineas.push(...fila(`${datos.cliente.etiqueta_documento}:`, datos.cliente.numero_documento))
  if (datos.cajero) lineas.push(...fila('Cajero:', datos.cajero))
  lineas.push(separador)

  for (const item of datos.items) {
    const unidad = item.unidad ? ` (${item.unidad})` : ''
    const codigo = item.codigo ? `${item.codigo} ` : ''
    lineas.push(...texto(`${codigo}${item.descripcion}${unidad}`))
    lineas.push(...fila(`  ${item.cantidad} x ${importe(item.precio_unitario)}`, importe(item.importe)))
  }
  lineas.push(...fila('Items:', String(totalItemsTicket(datos))))
  lineas.push(separador)

  if (datos.totales.gravada > 0) lineas.push(...fila('OP. GRAVADA', `S/ ${importe(datos.totales.gravada)}`))
  if (datos.totales.exonerada > 0) lineas.push(...fila('OP. EXONERADA', `S/ ${importe(datos.totales.exonerada)}`))
  if (datos.totales.inafecta > 0) lineas.push(...fila('OP. INAFECTA', `S/ ${importe(datos.totales.inafecta)}`))
  lineas.push(...fila(`IGV (${datos.totales.porcentaje_igv}%)`, `S/ ${importe(datos.totales.igv)}`))
  lineas.push(...fila('TOTAL', `S/ ${importe(datos.totales.total)}`, { negrita: true }))
  const efectivo = lineasEfectivo(datos)
  if (efectivo) {
    lineas.push(...fila('Recibido', `S/ ${importe(efectivo.recibido)}`))
    lineas.push(...fila('Vuelto', `S/ ${importe(efectivo.vuelto)}`))
  }
  if (datos.importe_en_letras) lineas.push(...texto(datos.importe_en_letras.toUpperCase()))

  const pie: LineaTicket[] = []
  if (datos.leyenda) pie.push(...texto(datos.leyenda, centro))
  if (datos.consulta) pie.push(...texto(datos.consulta, centro))
  pie.push(...texto('¡Gracias por su preferencia!', { ...centro, negrita: true }))

  const qr = datos.qr ? (datos.qr.cadena?.trim() || cadenaQrSunat(datos.qr.campos)) : null

  return { ancho, columnas, lineas, qr, pie, cortar: true }
}

/**
 * Imprime un comprobante en la ticketera por el mejor camino disponible.
 *
 * - En la app de escritorio (Tauri) arma el ESC/POS y lo manda en RAW a la
 *   cola elegida: la de `opciones.impresora`, si no la configurada en
 *   Configuración (`impresora_termica`), y si no la predeterminada de Windows.
 * - En el navegador compone el HTML térmico con su QR y abre el diálogo de
 *   impresión solo con el ticket (`window.print()` en un iframe aislado).
 *
 * Los errores de la ticketera se propagan: un ticket que no sale tiene que
 * notarse en el mostrador.
 */
export async function imprimirComprobanteTermico(
  datos: DatosTicketTermico,
  // eslint-disable-next-line no-unused-vars
  opciones?: { ancho?: AnchoTicketTermico; impresora?: string | null; alUsarRespaldo?: (motivo: string) => void },
): Promise<ViaImpresion> {
  const ancho = resolverAncho(opciones?.ancho ?? datos.ancho_ticket)
  const impresora = opciones?.impresora?.trim() || datos.impresora_termica?.trim() || null
  const ticket = ticketTermicoNativo(datos, { ancho })

  // En escritorio el HTML (con el QR rasterizado) solo se arma si la
  // ticketera falla y hace falta el respaldo.
  const html = esEscritorio()
    ? () => renderizarTicketTermico(datos, { ancho })
    : await renderizarTicketTermico(datos, { ancho })

  return imprimirTicketTermico(ticket, { impresora, html, alUsarRespaldo: opciones?.alUsarRespaldo })
}
