import { beforeEach, describe, expect, it, vi } from 'vitest'

const imprimirTicketTermico = vi.fn(async () => 'nativo' as const)
const esEscritorio = vi.fn(() => true)

vi.mock('@/services/impresionNativa', () => ({
  imprimirTicketTermico: (...args: unknown[]) => imprimirTicketTermico(...(args as [])),
  esEscritorio: () => esEscritorio(),
}))

import {
  htmlTicketCierre,
  imprimirCierreTermico,
  ticketCierreNativo,
  type DatosCierreCaja,
} from '../ticketCierre'

const cierre: DatosCierreCaja = {
  sesion: { id: 12, estado: 'cerrada', cajero: 'Rutherford Rafaile', abierta_en: '2026-12-06T13:00:00Z', cerrada_en: '2026-12-07T01:30:00Z' },
  ventas: { cantidad: 3, gravada: 50.85, exonerada: 0, inafecta: 0, igv: 9.15, total: 60, anuladas: 1, total_anuladas: 5 },
  comprobantes: [{ tipo: 'boleta', serie: 'B001', desde: 'B001-00000001', hasta: 'B001-00000003', cantidad: 3, total: 60 }],
  medios: [
    { medio: 'efectivo', etiqueta: 'Efectivo', ventas: 1, monto: 20 },
    { medio: 'yape', etiqueta: 'Yape', ventas: 1, monto: 10 },
    { medio: 'plin', etiqueta: 'Plin', ventas: 0, monto: 0 },
    { medio: 'tarjeta', etiqueta: 'Tarjeta', ventas: 1, monto: 30 },
  ],
  arqueo: { monto_inicial: 100, ventas_efectivo: 20, ingresos: 0, egresos: 0, monto_esperado: 120, monto_contado: 118, diferencia: -2 },
  emisor: { ruc: '10075148297', razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN', nombre_comercial: 'BOTICAS SAN JUAN', telefono: '963341343' },
  ancho_ticket: '80mm',
  impresora_termica: 'F_ELECT METRITO',
  generado_en: '2026-12-07T01:31:00Z',
}

describe('ticket térmico de cierre de caja', () => {
  beforeEach(() => {
    imprimirTicketTermico.mockClear()
    esEscritorio.mockReturnValue(true)
  })

  it('lleva el mismo encabezado que el comprobante, en el orden de SYSVGES', () => {
    const datos = { ...cierre, emisor: { ...cierre.emisor, email: 'boticassanjuan16@gmail.com' } }
    const texto = ticketCierreNativo(datos).lineas.map((l) => l.texto)
    expect(texto[0]).toBe('BOTICAS SAN JUAN')
    expect(texto).toContain('R.U.C.: 10075148297')
    expect(texto.join(' ')).toContain('Telefono: 963341343 Correo: boticassanjuan16@gmail.com')
    expect(htmlTicketCierre(datos)).toContain('Venta de Productos Farmacéuticos')
  })

  it('arma el ESC/POS sin QR, con turno, rango, totales, medios y arqueo', () => {
    const t = ticketCierreNativo(cierre)
    const texto = t.lineas.map((l) => l.texto)

    expect(t.qr).toBeNull()
    expect(t.columnas).toBe(48)
    expect(texto.every((l) => l.length <= 48)).toBe(true)
    expect(texto).toContain('CIERRE DE CAJA')
    expect(texto.some((l) => l.startsWith('Cajero:') && l.endsWith('Rutherford Rafaile'))).toBe(true)
    expect(texto.some((l) => l.startsWith('Del:') && l.endsWith('B001-00000001'))).toBe(true)
    expect(texto.some((l) => l.startsWith('Al:') && l.endsWith('B001-00000003'))).toBe(true)
    expect(texto.some((l) => l.startsWith('Valor de venta:') && l.endsWith('S/ 50.85'))).toBe(true)
    expect(texto.some((l) => l.startsWith('I.G.V.:') && l.endsWith('S/ 9.15'))).toBe(true)
    expect(texto.some((l) => l.startsWith('TOTAL VENTAS:') && l.endsWith('S/ 60.00'))).toBe(true)
    for (const medio of ['Efectivo:', 'Yape:', 'Plin:', 'Tarjeta:']) {
      expect(texto.some((l) => l.startsWith(medio))).toBe(true)
    }
    expect(texto.some((l) => l.startsWith('Diferencia:') && l.endsWith('S/ -2.00'))).toBe(true)
  })

  it('en 58 mm respeta 32 columnas', () => {
    const t = ticketCierreNativo(cierre, { ancho: '58mm' })
    expect(t.lineas.every((l) => l.texto.length <= 32)).toBe(true)
  })

  it('un turno abierto se rotula como corte parcial', () => {
    const abierto = { ...cierre, sesion: { ...cierre.sesion, estado: 'abierta', cerrada_en: null }, arqueo: { ...cierre.arqueo, monto_contado: null, diferencia: null } }
    const texto = ticketCierreNativo(abierto).lineas.map((l) => l.texto)
    expect(texto).toContain('CORTE DE CAJA (TURNO ABIERTO)')
    expect(texto.some((l) => l.startsWith('Diferencia:'))).toBe(false)
  })

  it('el HTML del navegador dice lo mismo', () => {
    const html = htmlTicketCierre(cierre)
    expect(html).toContain('CIERRE DE CAJA')
    expect(html).toContain('B001-00000003')
    expect(html).toContain('Yape:')
    expect(html).toContain('size: 80mm auto')
  })

  it('imprime por la cola configurada en escritorio y con HTML en el navegador', async () => {
    await imprimirCierreTermico(cierre)
    expect(imprimirTicketTermico).toHaveBeenLastCalledWith(
      expect.objectContaining({ qr: null }),
      expect.objectContaining({ impresora: 'F_ELECT METRITO', html: expect.stringContaining('CIERRE DE CAJA') }),
    )

    esEscritorio.mockReturnValue(false)
    await imprimirCierreTermico(cierre)
    const [, opciones] = imprimirTicketTermico.mock.calls.at(-1) as unknown as [unknown, { html?: string }]
    expect(opciones.html).toContain('CIERRE DE CAJA')
  })
})
