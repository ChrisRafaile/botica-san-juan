import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import api from '@/services/api'
import {
  etiquetaPeriodo,
  guardarEnCarpetaContable,
  leerConfiguracionContable,
  guardarConfiguracionContable,
  mesAnteriorLima,
  nombreExportacion,
  periodoLegible,
  registrarExportacion,
  resumenParaWhatsapp,
  ultimaExportacion,
} from '../services/exportacionContable'
import { generarSiFalta, reiniciarExportacionAutomatica } from '../composables/useExportacionAutomatica'

vi.mock('@/services/api', () => ({ default: { get: vi.fn() } }))

const invoke = vi.fn()
vi.mock('@tauri-apps/api/core', () => ({ invoke: (...args: unknown[]) => invoke(...args) }))

const comoEscritorio = () => {
  ;(window as unknown as Record<string, unknown>).__TAURI_INTERNALS__ = {}
}

describe('nombres y periodos', () => {
  it('usa AAAA-MM para un mes completo y el rango para lo demás', () => {
    expect(etiquetaPeriodo({ mes: '2026-11' })).toBe('2026-11')
    expect(etiquetaPeriodo({ desde: '2026-02-01' })).toBe('2026-02')
    expect(etiquetaPeriodo({ desde: '2028-02-01', hasta: '2028-02-29' })).toBe('2028-02')
    expect(etiquetaPeriodo({ desde: '2026-11-01', hasta: '2026-11-15' })).toBe('2026-11-01_al_2026-11-15')
    expect(etiquetaPeriodo({ desde: '2026-11-03' })).toBe('2026-11-03_al_2026-11-30')
  })

  it('separa el Excel oficial del interno y nombra el paquete', () => {
    expect(nombreExportacion('xlsx', { mes: '2026-11' })).toBe('Registro_Ventas_2026-11.xlsx')
    expect(nombreExportacion('xlsx', { mes: '2026-11', incluir_notas_venta: true })).toBe('Registro_Ventas_Interno_2026-11.xlsx')
    expect(nombreExportacion('csv', { mes: '2026-11' })).toBe('Registro_Ventas_2026-11.csv')
    expect(nombreExportacion('paquete', { mes: '2026-11' })).toBe('Paquete_Contable_2026-11.zip')
  })

  it('el mes anterior se calcula en hora de Lima', () => {
    // 1 de diciembre 03:00 UTC = 30 de noviembre 22:00 en Lima → mes anterior: octubre.
    expect(mesAnteriorLima(new Date('2026-12-01T03:00:00Z'))).toBe('2026-10')
    expect(mesAnteriorLima(new Date('2026-12-01T15:00:00Z'))).toBe('2026-11')
    expect(mesAnteriorLima(new Date('2027-01-01T15:00:00Z'))).toBe('2026-12')
  })

  it('arma el resumen para WhatsApp con el periodo legible', () => {
    const texto = resumenParaWhatsapp({ mes: '2026-11' }, {
      comprobantes: 1234, base_gravada: 10500.5, exonerado: 320, inafecto: 0, igv: 1890.09, total: 12710.59,
    })
    expect(periodoLegible({ mes: '2026-11' })).toBe('Noviembre 2026')
    expect(texto.split('\n')).toEqual([
      '*Registro de ventas · Noviembre 2026*',
      'Botica San Juan',
      '',
      'Comprobantes emitidos: 1234',
      'Base gravada: S/ 10,500.50',
      'Exonerado: S/ 320.00',
      'IGV: S/ 1,890.09',
      '*Total: S/ 12,710.59*',
    ])
  })
})

describe('configuración y registro locales', () => {
  beforeEach(() => localStorage.clear())
  afterEach(() => {
    delete (window as unknown as Record<string, unknown>).__TAURI_INTERNALS__
  })

  it('la generación automática viene activa solo en escritorio', () => {
    expect(leerConfiguracionContable()).toEqual({ carpetaBase: '', autoGenerar: false })
    comoEscritorio()
    expect(leerConfiguracionContable()).toEqual({ carpetaBase: '', autoGenerar: true })
    guardarConfiguracionContable({ carpetaBase: '  D:\\OneDrive\\Contabilidad ', autoGenerar: false })
    expect(leerConfiguracionContable()).toEqual({ carpetaBase: 'D:\\OneDrive\\Contabilidad', autoGenerar: false })
  })

  it('recuerda la última exportación de cada periodo', () => {
    expect(ultimaExportacion('2026-11')).toBeNull()
    registrarExportacion('2026-11', 'Registro_Ventas_2026-11.xlsx', 'C:\\x\\Registro_Ventas_2026-11.xlsx', 1000)
    expect(ultimaExportacion('2026-11')).toEqual({
      fecha: 1000, archivo: 'Registro_Ventas_2026-11.xlsx', ruta: 'C:\\x\\Registro_Ventas_2026-11.xlsx',
    })
    expect(ultimaExportacion('2026-10')).toBeNull()
  })
})

describe('escritorio (Tauri)', () => {
  beforeEach(() => {
    localStorage.clear()
    invoke.mockReset()
    vi.mocked(api.get).mockReset()
    reiniciarExportacionAutomatica()
    comoEscritorio()
  })
  afterEach(() => {
    delete (window as unknown as Record<string, unknown>).__TAURI_INTERNALS__
  })

  it('manda el archivo como binario con la carpeta base codificada', async () => {
    guardarConfiguracionContable({ carpetaBase: 'C:\\Users\\José\\OneDrive', autoGenerar: true })
    invoke.mockResolvedValue({ ruta: 'C:\\r.xlsx', carpeta: 'C:\\' })

    await guardarEnCarpetaContable(new Blob(['hola']), 'Registro_Ventas_2026-11.xlsx', { mes: '2026-11' })

    const [comando, cuerpo, opciones] = invoke.mock.calls[0] as [string, Uint8Array, { headers: Record<string, string> }]
    expect(comando).toBe('guardar_exportacion_contable')
    expect(cuerpo).toBeInstanceOf(Uint8Array)
    expect(new TextDecoder().decode(cuerpo)).toBe('hola')
    expect(opciones.headers).toEqual({
      'x-nombre': 'Registro_Ventas_2026-11.xlsx',
      'x-anio': '2026',
      'x-mes': '11',
      'x-carpeta-base': encodeURIComponent('C:\\Users\\José\\OneDrive'),
    })
  })

  it('el 1ro de mes genera el Excel oficial del mes anterior si no está en la carpeta', async () => {
    invoke.mockImplementation(async (comando: string) => {
      if (comando === 'estado_exportacion_contable') return { ruta: 'C:\\c\\Registro_Ventas_2026-11.xlsx', existe: false, modificado_ms: null }
      if (comando === 'guardar_exportacion_contable') return { ruta: 'C:\\c\\2026\\11-Noviembre\\Registro_Ventas_2026-11.xlsx', carpeta: 'C:\\c\\2026\\11-Noviembre' }
      throw new Error(comando)
    })
    vi.mocked(api.get).mockResolvedValue({ data: new Blob(['xlsx']), headers: {} })

    const hecho = await generarSiFalta(new Date('2026-12-01T14:00:00Z'))

    expect(invoke).toHaveBeenCalledWith('estado_exportacion_contable', {
      carpetaBase: null, anio: 2026, mes: 11, nombre: 'Registro_Ventas_2026-11.xlsx',
    }, undefined)
    // Oficial: sin notas de venta.
    expect(api.get).toHaveBeenCalledWith('/reportes/registro-ventas/xlsx', expect.objectContaining({ params: { mes: '2026-11' } }))
    expect(hecho?.ruta).toBe('C:\\c\\2026\\11-Noviembre\\Registro_Ventas_2026-11.xlsx')
    expect(ultimaExportacion('2026-11')?.archivo).toBe('Registro_Ventas_2026-11.xlsx')

    // En la misma sesión no se vuelve a revisar.
    invoke.mockClear()
    expect(await generarSiFalta(new Date('2026-12-01T16:00:00Z'))).toBeNull()
    expect(invoke).not.toHaveBeenCalled()
  })

  it('no descarga nada si el archivo del mes anterior ya existe', async () => {
    invoke.mockResolvedValue({ ruta: 'x', existe: true, modificado_ms: 1 })
    expect(await generarSiFalta(new Date('2026-12-05T14:00:00Z'))).toBeNull()
    expect(api.get).not.toHaveBeenCalled()
  })

  it('no hace nada con la opción apagada', async () => {
    guardarConfiguracionContable({ carpetaBase: '', autoGenerar: false })
    expect(await generarSiFalta(new Date('2026-12-01T14:00:00Z'))).toBeNull()
    expect(invoke).not.toHaveBeenCalled()
  })
})

describe('navegador', () => {
  it('la generación automática no corre fuera de la app de escritorio', async () => {
    invoke.mockReset()
    reiniciarExportacionAutomatica()
    expect(await generarSiFalta(new Date('2026-12-01T14:00:00Z'))).toBeNull()
    expect(invoke).not.toHaveBeenCalled()
  })
})
