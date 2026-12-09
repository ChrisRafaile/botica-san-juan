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
    localStorage.clear()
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
    ['registro-xlsx', 'xlsx', 'Registro_Ventas_2026-11.xlsx'],
    ['registro-csv', 'csv', 'Registro_Ventas_2026-11.csv'],
    ['registro-paquete', 'paquete', 'Paquete_Contable_2026-11.zip'],
  ])('el botón %s descarga el formato %s como blob con el nombre del periodo', async (boton, formato, nombre) => {
    vi.mocked(api.get).mockResolvedValue({
      data: new Blob(['x']),
      // Aunque la API desplegada mande el nombre antiguo, sale el del periodo.
      headers: { 'content-disposition': 'attachment; filename=registro-ventas-2026-11-01-al-2026-11-30.xlsx' },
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

  it('el Excel oficial va sin notas de venta por defecto y el interno las incluye', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: new Blob(['x']), headers: {} })
    const w = mount(RegistroVentasContable)
    await w.find('[data-test="registro-mes"]').setValue('2026-11')

    const check = w.find('input[type="checkbox"]').element as HTMLInputElement
    expect(check.checked).toBe(false)

    await w.find('[data-test="registro-xlsx"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/reportes/registro-ventas/xlsx', expect.objectContaining({ params: { mes: '2026-11' } }))
    expect(notifySuccess).toHaveBeenLastCalledWith(expect.any(String), 'Registro_Ventas_2026-11.xlsx')

    await w.find('[data-test="registro-interno"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/reportes/registro-ventas/xlsx', expect.objectContaining({
      params: { mes: '2026-11', incluir_notas_venta: '1' },
    }))
    expect(notifySuccess).toHaveBeenLastCalledWith(expect.any(String), 'Registro_Ventas_Interno_2026-11.xlsx')
  })

  it('copia al portapapeles el resumen oficial del periodo para WhatsApp', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { clipboard: { writeText } })
    vi.mocked(api.get).mockResolvedValue({ data: respuesta })
    const w = mount(RegistroVentasContable)
    await w.find('[data-test="registro-mes"]').setValue('2026-11')
    await w.find('input[type="checkbox"]').setValue(true)

    await w.find('[data-test="registro-whatsapp"]').trigger('click')
    await flushPromises()

    // Aunque el check de notas esté marcado, el resumen es el del contador.
    expect(api.get).toHaveBeenCalledWith('/reportes/registro-ventas', { params: { mes: '2026-11' } })
    const texto = writeText.mock.calls[0]?.[0] as string
    expect(texto).toContain('Noviembre 2026')
    expect(texto).toContain('Comprobantes emitidos: 1')
    expect(texto).toContain('Base gravada: S/ 100.00')
    expect(texto).toContain('Exonerado: S/ 0.00')
    expect(texto).toContain('IGV: S/ 18.00')
    expect(texto).toContain('Total: S/ 118.00')
    expect(notifySuccess).toHaveBeenCalledWith('Resumen copiado', expect.stringContaining('Noviembre 2026'))
  })

  it('muestra la fecha de la última exportación del periodo elegido', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: new Blob(['x']), headers: {} })
    const w = mount(RegistroVentasContable)
    await w.find('[data-test="registro-mes"]').setValue('2026-10')
    await flushPromises()
    expect(w.find('[data-test="registro-ultima-exportacion"]').text()).toContain('Octubre 2026 aún no se ha exportado')

    await w.find('[data-test="registro-xlsx"]').trigger('click')
    await flushPromises()
    const indicador = w.find('[data-test="registro-ultima-exportacion"]').text()
    expect(indicador).toContain('Última exportación de Octubre 2026')
    expect(indicador).toContain('Registro_Ventas_2026-10.xlsx')
  })

  it('en el navegador no muestra el botón de carpeta contable', () => {
    const w = mount(RegistroVentasContable)
    expect(w.find('[data-test="registro-abrir-carpeta"]').exists()).toBe(false)
  })

  it('avisa si la descarga del paquete falla', async () => {
    vi.mocked(api.get).mockRejectedValue(new Error('500'))
    const w = mount(RegistroVentasContable)
    await w.find('[data-test="registro-paquete"]').trigger('click')
    await flushPromises()

    expect(notifyError).toHaveBeenCalledWith('Descarga', 'No se pudo descargar el paquete contable.')
  })
})
