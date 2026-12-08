import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import RegistroVentasContable from '../components/RegistroVentasContable.vue'
import api from '@/services/api'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
  },
}))

const notifyError = vi.fn()
const notifySuccess = vi.fn()
vi.mock('../composables/useAdminToast', () => ({
  useAdminToast: () => ({ notifyError, notifySuccess }),
}))

const respuesta = {
  periodo: { desde: '2026-11-01', hasta: '2026-11-30' },
  resumen: { comprobantes: 1, base_gravada: 100, exonerado: 0, inafecto: 0, igv: 18, total: 118, por_estado: { aceptado: 1 } },
  avisos: ['1 comprobantes siguen pendientes de envío a la SUNAT: B001-12'],
  data: [
    {
      fecha_emision: '03/11/2026', tipo_comprobante: '01', serie: 'F001', numero: 5,
      tipo_documento_cliente: 'RUC', numero_documento_cliente: '20123456789', cliente: 'DROGUERIA SAC',
      base_gravada: 100, exonerado: 0, inafecto: 0, igv: 18, total: 118, estado_sunat: 'aceptado',
    },
  ],
}

describe('RegistroVentasContable', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
    notifyError.mockReset()
    notifySuccess.mockReset()
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }))
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('selecciona por defecto el mes actual en zona horaria America/Lima', () => {
    // 2026-05-01 02:30 UTC corresponde al 2026-04-30 21:30 en Lima (-05:00)
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-05-01T02:30:00Z'))

    const w = mount(RegistroVentasContable)
    const inputMes = w.find('[data-test="registro-mes"]').element as HTMLInputElement
    expect(inputMes.value).toBe('2026-04')
  })

  it('revisa el mes elegido y muestra resumen, avisos y filas', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: respuesta })
    const w = mount(RegistroVentasContable)

    await w.find('[data-test="registro-mes"]').setValue('2026-11')
    await w.find('[data-test="registro-revisar"]').trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith('/reportes/registro-ventas', { params: { mes: '2026-11' } })
    const resumen = w.find('[data-test="registro-resumen"]')
    expect(resumen.text()).toContain('S/ 118.00')
    expect(resumen.text()).toContain('siguen pendientes')
    expect(resumen.text()).toContain('F001-5')
    expect(resumen.text()).toContain('RUC 20123456789')
  })

  it.each([
    ['registro-xlsx', 'xlsx', 'registro-ventas-2026-11-01-al-2026-11-30.xlsx'],
    ['registro-csv', 'csv', 'registro-ventas-2026-11-01-al-2026-11-30.csv'],
    ['registro-paquete', 'paquete', 'paquete-contable-2026-11-01-al-2026-11-30.zip'],
  ])('el botón %s descarga el formato %s como blob con el nombre del servidor', async (boton, formato, nombre) => {
    vi.mocked(api.get).mockResolvedValue({
      data: new Blob(['x']),
      headers: { 'content-disposition': `attachment; filename=${nombre}` },
    })
    const w = mount(RegistroVentasContable)
    await w.find('[data-test="registro-mes"]').setValue('2026-11')
    await w.find(`[data-test="${boton}"]`).trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledWith(`/reportes/registro-ventas/${formato}`, expect.objectContaining({
      params: { mes: '2026-11' },
      responseType: 'blob',
    }))
    expect(notifySuccess).toHaveBeenCalledWith(expect.any(String), nombre)
    expect(notifyError).not.toHaveBeenCalled()
  })

  it('avisa si la descarga del paquete falla', async () => {
    vi.mocked(api.get).mockRejectedValue(new Error('500'))
    const w = mount(RegistroVentasContable)
    await w.find('[data-test="registro-paquete"]').trigger('click')
    await flushPromises()

    expect(notifyError).toHaveBeenCalledWith('Descarga', 'No se pudo descargar el paquete contable.')
  })
})
