import { beforeEach, describe, expect, it, vi } from 'vitest'

const imprimirTicketTermico = vi.fn(async () => 'nativo' as const)
const esEscritorio = vi.fn(() => true)

vi.mock('@/services/impresionNativa', () => ({
  imprimirTicketTermico: (...args: unknown[]) => imprimirTicketTermico(...(args as [])),
  esEscritorio: () => esEscritorio(),
}))

import {
  filaDosColumnas,
  imprimirComprobanteTermico,
  partirTexto,
  ticketTermicoNativo,
  type DatosTicketTermico,
} from '../comprobante'

const QR = {
  campos: {
    ruc: '10075148297', tipo: '03', serie: 'B001', correlativo: '00000007', igv: '3.60',
    total: '23.60', fecha: '2026-12-05', tipo_doc_cliente: '1', num_doc_cliente: '45678912',
    hash: 'abc123hash=',
  },
  cadena: '10075148297|03|B001|00000007|3.60|23.60|2026-12-05|1|45678912|abc123hash=',
}

const datos: DatosTicketTermico = {
  emisor: {
    ruc: '10075148297',
    razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
    nombre_comercial: 'BOTICAS SAN JUAN',
    direccion: 'Av. San Juan 100, Lima',
  },
  comprobante: {
    denominacion: 'Boleta de venta electrónica',
    serie: 'B001',
    numero: '00000007',
    identificador: 'B001-00000007',
    fecha_emision: '05/12/2026',
    hora_emision: '18:30',
    medio_pago: 'Efectivo',
  },
  cliente: { etiqueta_documento: 'DNI', numero_documento: '45678912', nombre: 'Juana Pérez' },
  items: [
    {
      descripcion: 'PARACETAMOL 500MG TABLETAS RECUBIERTAS CAJA X 100 UNIDADES',
      cantidad: 2,
      unidad: 'blíster',
      precio_unitario: 11.8,
      importe: 23.6,
    },
  ],
  totales: { gravada: 20, exonerada: 0, inafecta: 0, igv: 3.6, porcentaje_igv: 18, total: 23.6 },
  importe_en_letras: 'SON: VEINTITRÉS CON 60/100 SOLES',
  qr: QR,

  consulta: 'Consulte su comprobante en www.sunat.gob.pe',
  ancho_ticket: '80mm',
  impresora_termica: 'TICKET METRITO',
}

describe('corte de texto para la ticketera', () => {
  it('parte por palabras y corta las que no caben', () => {
    expect(partirTexto('uno dos tres', 7)).toEqual(['uno dos', 'tres'])
    expect(partirTexto('ABCDEFGHIJ', 4)).toEqual(['ABCD', 'EFGH', 'IJ'])
  })

  it('alinea la etiqueta a la izquierda y el valor a la derecha', () => {
    expect(filaDosColumnas('TOTAL', 'S/ 23.60', 20)).toEqual(['TOTAL       S/ 23.60'])
    const larga = filaDosColumnas('una etiqueta bastante larga', '9.99', 12)
    expect(larga.at(-1)).toBe('        9.99')
  })
})

describe('ticketTermicoNativo', () => {
  it('respeta las 48 columnas de 80 mm y lleva QR, pie y corte', () => {
    const t = ticketTermicoNativo(datos)
    expect(t.ancho).toBe('80mm')
    expect(t.columnas).toBe(48)
    for (const l of [...t.lineas, ...(t.pie ?? [])]) {
      expect(l.texto.length).toBeLessThanOrEqual(l.doble ? 24 : 48)
    }
    expect(t.qr).toBe(QR.cadena)
    expect(t.cortar).toBe(true)
    expect(t.lineas[0]).toMatchObject({ texto: 'BOTICAS SAN JUAN', doble: true, alineacion: 'centro' })
    expect(t.lineas.some((l) => l.texto.includes('R.U.C.: 10075148297'))).toBe(true)
    expect(t.lineas.some((l) => l.texto.startsWith('TOTAL') && l.texto.endsWith('S/ 23.60') && l.negrita)).toBe(true)
    expect(t.pie?.at(-1)?.texto).toBe('¡Gracias por su preferencia!')
  })

  it('usa 32 columnas en 58 mm y arma la cadena QR si no llega', () => {
    const t = ticketTermicoNativo({ ...datos, qr: { campos: QR.campos } }, { ancho: '58mm' })
    expect(t.columnas).toBe(32)
    expect(t.lineas.every((l) => l.texto.length <= 32)).toBe(true)
    expect(t.qr).toBe(QR.cadena)
  })
})

describe('imprimirComprobanteTermico', () => {
  beforeEach(() => {
    imprimirTicketTermico.mockClear()
  })

  it('en escritorio manda el ESC/POS a la cola configurada y deja el HTML solo como respaldo', async () => {
    esEscritorio.mockReturnValue(true)
    await expect(imprimirComprobanteTermico(datos)).resolves.toBe('nativo')
    const [ticket, opciones] = imprimirTicketTermico.mock.calls[0] as unknown as [{ columnas: number }, { impresora: string; html: () => Promise<string> }]
    expect(ticket.columnas).toBe(48)
    expect(opciones.impresora).toBe('TICKET METRITO')
    // No se arma hasta que haga falta; si se pide, es el ticket con su QR.
    expect(typeof opciones.html).toBe('function')
    expect(await opciones.html()).toContain('B001-00000007')
  })

  it('la impresora explícita manda; sin ninguna se deja a la predeterminada', async () => {
    esEscritorio.mockReturnValue(true)
    await imprimirComprobanteTermico(datos, { impresora: 'F_ELECT METRITO' })
    await imprimirComprobanteTermico({ ...datos, impresora_termica: null as unknown as string })
    expect((imprimirTicketTermico.mock.calls[0] as unknown[])[1]).toMatchObject({ impresora: 'F_ELECT METRITO' })
    expect((imprimirTicketTermico.mock.calls[1] as unknown[])[1]).toMatchObject({ impresora: null })
  })

  it('en el navegador pasa el HTML térmico para el diálogo de impresión', async () => {
    esEscritorio.mockReturnValue(false)
    await imprimirComprobanteTermico(datos)
    const opciones = (imprimirTicketTermico.mock.calls[0] as unknown[])[1] as { html: string }
    expect(opciones.html).toContain('B001-00000007')
    expect(opciones.html).toContain('data:image/png')
  })
})

describe('paridad con el ticket del sistema anterior (ITICKET_FAC1)', () => {
  const venta: DatosTicketTermico = {
    ...datos,
    emisor: { ...datos.emisor, telefono: '963341343' },
    cajero: 'Rutherford Rafaile',
    items: [
      { codigo: '7750182000123', descripcion: 'PARACETAMOL 500 mg', cantidad: 2, precio_unitario: 1.5, importe: 3 },
      { codigo: '42', descripcion: 'ALCOHOL 70%', cantidad: 1, precio_unitario: 5, importe: 5 },
    ],
    pagos: [{ medio: 'efectivo', etiqueta: 'Efectivo', monto: 8, recibido: 20, vuelto: 12 }],
  }
  const textos = (d: DatosTicketTermico) => ticketTermicoNativo(d).lineas.map((l) => l.texto)

  it('lleva teléfono, lema, cajero, código por línea e ítems', () => {
    const t = textos(venta)
    expect(t.some((l) => l.startsWith('Telefono: 963341343'))).toBe(true)
    expect(t.join(' ')).toContain('Venta de Productos Farmacéuticos y de Tocador de Calidad y Garantía')
    expect(t.some((l) => l.startsWith('Cajero:') && l.endsWith('Rutherford Rafaile'))).toBe(true)
    expect(t.some((l) => l.startsWith('7750182000123 PARACETAMOL'))).toBe(true)
    expect(t.some((l) => l.startsWith('Items:') && l.endsWith('3'))).toBe(true)
  })

  it('en efectivo imprime Recibido y Vuelto; con Yape no', () => {
    const t = textos(venta)
    expect(t.some((l) => l.startsWith('Recibido') && l.endsWith('S/ 20.00'))).toBe(true)
    expect(t.some((l) => l.startsWith('Vuelto') && l.endsWith('S/ 12.00'))).toBe(true)

    const yape = textos({ ...venta, pagos: [{ medio: 'yape', etiqueta: 'Yape', monto: 8 }] })
    expect(yape.some((l) => l.startsWith('Recibido'))).toBe(false)
  })

  it('el lema sale aunque un servidor antiguo no lo mande', () => {
    expect(textos(datos).join(' ')).toContain('Calidad y Garantía')
  })
})
