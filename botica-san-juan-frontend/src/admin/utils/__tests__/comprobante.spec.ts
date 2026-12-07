import { describe, expect, it } from 'vitest'
import {
  htmlTicketTermico,
  motivoNoEmitible,
  puedeFactura,
  renderizarTicketTermico,
  tieneRuc,
  type DatosTicketTermico,
} from '../comprobante'

const base = { tipoDocumento: 'sin_documento', documento: '', nombre: '', total: 10 }

const ticketBase: DatosTicketTermico = {
  emisor: {
    ruc: '10075148297',
    razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
    nombre_comercial: 'BOTICAS SAN JUAN',
    direccion: 'Av. San Juan 100, Lima',
    telefono: '987654321',
    horario: 'Lun a Dom 8:00 - 22:00',
  },
  comprobante: {
    denominacion: 'BOLETA DE VENTA ELECTRÓNICA',
    serie: 'B001',
    numero: '00000007',
    identificador: 'B001-00000007',
    fecha_emision: '2026-12-05',
    hora_emision: '18:30',
    medio_pago: 'Efectivo',
  },
  cliente: {
    etiqueta_documento: 'DNI',
    numero_documento: '45678912',
    nombre: 'Juana Pérez',
  },
  items: [
    { descripcion: 'PARACETAMOL 500MG', cantidad: 2, unidad: 'blíster', precio_unitario: 11.8, importe: 23.6 },
  ],
  totales: {
    gravada: 20,
    exonerada: 0,
    inafecta: 0,
    igv: 3.6,
    porcentaje_igv: 18,
    total: 23.6,
  },
  importe_en_letras: 'SON: VEINTITRÉS CON 60/100 SOLES',
  qr: {
    campos: {
      ruc: '10075148297',
      tipo: '03',
      serie: 'B001',
      correlativo: '00000007',
      igv: '3.60',
      total: '23.60',
      fecha: '2026-12-05',
      tipo_doc_cliente: '1',
      num_doc_cliente: '45678912',
      hash: 'abc123hash=',
    },
  },
  leyenda: 'Representación impresa de la Boleta de Venta Electrónica',
  consulta: 'Consulte en https://e-consulta.sunat.gob.pe',
  ancho_ticket: '80mm',
}

describe('reglas de comprobante del POS', () => {
  it('boleta sin documento es válida hasta S/ 700', () => {
    expect(motivoNoEmitible({ ...base, tipo: 'boleta', total: 700 })).toBeNull()
  })

  it('boleta de más de S/ 700 exige documento', () => {
    expect(motivoNoEmitible({ ...base, tipo: 'boleta', total: 700.01 })).toMatch(/exige el documento/)
    expect(motivoNoEmitible({ ...base, tipo: 'boleta', total: 900, tipoDocumento: 'dni', documento: '45678912' })).toBeNull()
  })

  it('factura exige RUC de 11 dígitos y razón social', () => {
    expect(motivoNoEmitible({ ...base, tipo: 'factura' })).toMatch(/RUC/)
    expect(motivoNoEmitible({ ...base, tipo: 'factura', tipoDocumento: 'ruc', documento: '20123456789' }))
      .toMatch(/razón social/)
    expect(motivoNoEmitible({
      ...base, tipo: 'factura', tipoDocumento: 'ruc', documento: '20123456789', nombre: 'CLINICA SAC',
    })).toBeNull()
  })

  it('un DNI o C.E. con 11 caracteres no cuentan como RUC', () => {
    expect(tieneRuc('dni', '20123456789')).toBe(false)
    expect(tieneRuc('ce', '20123456789')).toBe(false)
    expect(tieneRuc('ruc', '10075148297')).toBe(true)
    expect(tieneRuc('ruc', '20123456789')).toBe(true)
    expect(tieneRuc('ruc', '2012345678')).toBe(false)
  })

  it('el botón Factura solo se habilita con RUC y nombre', () => {
    expect(puedeFactura({ tipoDocumento: 'ruc', documento: '20123456789', nombre: '' })).toBe(false)
    expect(puedeFactura({ tipoDocumento: 'ruc', documento: '10075148297', nombre: 'RAFAILE ORUE' })).toBe(true)
  })
})

describe('plantilla de ticket térmico (80 mm POS-80C y 58 mm)', () => {
  it('genera ticket 80mm con 72.1mm imprimibles, encabezado real y QR SUNAT centrado', async () => {
    const html = await renderizarTicketTermico(ticketBase)

    expect(html).toContain('size: 80mm auto;')
    expect(html).toContain('width: 72.1mm;')
    expect(html).toContain('data-imprimible-mm="72.1"')
    expect(html).toContain('BOTICAS SAN JUAN')
    expect(html).toContain('RAFAILE ORUE RUTHERFORD LINCOLN')
    expect(html).toContain('R.U.C.: 10075148297')
    expect(html).toContain('B001-00000007')
    expect(html).toContain('image-rendering: pixelated;')
    expect(html).toMatch(/src="data:image\/png;base64,/)
  })

  it('adapta el ancho a 58mm (48mm imprimibles) cuando se configura', () => {
    const html = htmlTicketTermico({ ...ticketBase, ancho_ticket: '58mm' }, 'data:image/png;base64,AAA')

    expect(html).toContain('size: 58mm auto;')
    expect(html).toContain('width: 48mm;')
    expect(html).toContain('data-imprimible-mm="48"')
    expect(html).toContain('width: 28mm;')
  })

  it('escapa caracteres HTML en los datos del cliente y productos', () => {
    const html = htmlTicketTermico(
      {
        ...ticketBase,
        cliente: { ...ticketBase.cliente, nombre: '<script>alert(1)</script>' },
      },
      'data:image/png;base64,AAA',
    )

    expect(html).not.toContain('<script>alert(1)</script>')
    expect(html).toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
  })
})
