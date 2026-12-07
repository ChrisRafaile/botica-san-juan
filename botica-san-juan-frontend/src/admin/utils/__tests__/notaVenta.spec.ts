import { beforeEach, describe, expect, it, vi } from 'vitest'

const imprimirTicketTermico = vi.fn(async () => 'nativo' as const)
const esEscritorio = vi.fn(() => true)
const apiGet = vi.fn()

vi.mock('@/services/impresionNativa', () => ({
  imprimirTicketTermico: (...args: unknown[]) => imprimirTicketTermico(...(args as [])),
  esEscritorio: () => esEscritorio(),
}))
vi.mock('@/services/api', () => ({ default: { get: (...args: unknown[]) => apiGet(...args) } }))

import {
  htmlTicketTermico,
  motivoNoEmitible,
  ticketTermicoNativo,
  type DatosTicketTermico,
} from '../comprobante'
import { imprimirTicketDeNotaVenta } from '../../services/ticketComprobante'

/** Lo que devuelve GET /pos/ventas/{id}/nota-venta/ticket. */
const nota: DatosTicketTermico = {
  emisor: {
    ruc: '10075148297',
    razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
    nombre_comercial: 'BOTICAS SAN JUAN',
    direccion: 'AV. SANTA ROSA 103 URB. LOS PINOS S.J.L. LIMA LIMA',
    telefono: '963341343',
    email: 'boticassanjuan16@gmail.com',
    lema: 'Venta de Productos Farmacéuticos y de Tocador de Calidad y Garantía',
  },
  comprobante: {
    denominacion: 'NOTA DE VENTA',
    serie: 'NV01',
    numero: '0000001',
    identificador: 'NV01-0000001',
    fecha_emision: '07/12/2026',
    hora_emision: '18:30',
    medio_pago: 'Efectivo',
  },
  cliente: { etiqueta_documento: 'SIN DOCUMENTO', numero_documento: '-', nombre: 'Cliente sin identificar' },
  items: [{ codigo: '7750000000017', descripcion: 'ACICLOVIR 200MG', cantidad: 4, unidad: 'UNIDAD', precio_unitario: 0.3, importe: 1.2 }],
  totales: { gravada: 1.02, exonerada: 0, inafecta: 0, igv: 0.18, porcentaje_igv: 18, total: 1.2 },
  importe_en_letras: 'SON: UNO CON 20/100 SOLES',
  qr: null,
  leyenda: 'Documento interno. No es comprobante de pago.',
  consulta: null,
  cajero: 'Raul',
  pagos: [{ medio: 'efectivo', etiqueta: 'Efectivo', monto: 1.2, recibido: 2, vuelto: 0.8 }],
  ancho_ticket: '80mm',
  impresora_termica: 'F_ELECT METRITO',
}

describe('nota de venta', () => {
  beforeEach(() => {
    imprimirTicketTermico.mockClear()
    apiGet.mockReset()
  })

  it('no tiene reglas de SUNAT: se puede emitir con cualquier importe y sin documento', () => {
    expect(motivoNoEmitible({ tipo: 'nota_venta', tipoDocumento: 'sin_documento', documento: '', nombre: '', total: 5000 })).toBeNull()
    expect(motivoNoEmitible({ tipo: 'boleta', tipoDocumento: 'sin_documento', documento: '', nombre: '', total: 5000 })).not.toBeNull()
  })

  it('el ticket ESC/POS dice NOTA DE VENTA, lleva el encabezado y no lleva QR', () => {
    const t = ticketTermicoNativo(nota)
    const textos = t.lineas.map((l) => l.texto)
    expect(t.qr).toBeNull()
    expect(t.cortar).toBe(true)
    expect(textos).toContain('NOTA DE VENTA')
    expect(textos).toContain('NV01-0000001')
    expect(textos).toContain('R.U.C.: 10075148297')
    expect(t.pie?.map((l) => l.texto).join(' ')).toContain('No es comprobante de pago')
  })

  it('el HTML de respaldo no dibuja el bloque del QR', () => {
    const html = htmlTicketTermico(nota, null)
    expect(html).toContain('NOTA DE VENTA')
    expect(html).not.toContain('qr-sunat"')
    expect(html).not.toContain('<section class="bloque-qr">')
  })

  it('pide el ticket al endpoint de la nota y lo manda a la cola configurada', async () => {
    esEscritorio.mockReturnValue(true)
    apiGet.mockResolvedValue({ data: nota })

    await expect(imprimirTicketDeNotaVenta(17)).resolves.toBe('nativo')

    expect(apiGet).toHaveBeenCalledWith('/pos/ventas/17/nota-venta/ticket')
    const [ticket, opciones] = imprimirTicketTermico.mock.calls[0] as unknown as [{ qr: string | null }, { impresora: string }]
    expect(ticket.qr).toBeNull()
    expect(opciones.impresora).toBe('F_ELECT METRITO')
  })
})
