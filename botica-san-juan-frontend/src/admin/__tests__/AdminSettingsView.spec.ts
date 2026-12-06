import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import api from '@/services/api'
import { validarRucSunat, type ConfiguracionFiscal } from '../services/configuracionFiscal'
import AdminSettingsView from '../views/AdminSettingsView.vue'

const fiscalReal: ConfiguracionFiscal = {
  ruc: '10075148297',
  razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
  nombre_comercial: 'BOTICAS SAN JUAN',
  direccion: 'Av. San Juan 100, Lima',
  telefono: '987654321',
  correo: 'contacto@boticasanjuan.pe',
  horario: 'Lun a Dom 8:00 - 22:00',
  igv: 18,
  ancho_ticket: '80mm',
  impresora_termica: 'F_ELECT METRITO',
}

afterEach(() => vi.restoreAllMocks())

describe('validarRucSunat', () => {
  it('acepta el RUC real de persona natural (10) y persona jurídica (20)', () => {
    expect(validarRucSunat('10075148297')).toBe(true)
    expect(validarRucSunat('20000000001')).toBe(true)
  })

  it('rechaza prefijos inválidos, longitudes incorrectas o dígito verificador erróneo', () => {
    expect(validarRucSunat('10075148296')).toBe(false)
    expect(validarRucSunat('30075148297')).toBe(false)
    expect(validarRucSunat('1007514829')).toBe(false)
    expect(validarRucSunat('ABCDEFGHIJK')).toBe(false)
  })
})

describe('AdminSettingsView (configuración fiscal e impresora)', () => {
  const montar = () => mount(AdminSettingsView, {
    global: {
      stubs: {
        ConfigMediosQr: true,
      },
    },
  })

  it('carga los datos fiscales desde el backend al montarse', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: fiscalReal } as never)

    const wrapper = montar()
    await flushPromises()

    expect(get).toHaveBeenCalledWith('/configuracion/fiscal')
    expect((wrapper.find('[data-test="input-ruc"]').element as HTMLInputElement).value).toBe('10075148297')
    expect((wrapper.find('[data-test="input-razon-social"]').element as HTMLInputElement).value)
      .toBe('RAFAILE ORUE RUTHERFORD LINCOLN')
    expect((wrapper.find('[data-test="input-nombre-comercial"]').element as HTMLInputElement).value)
      .toBe('BOTICAS SAN JUAN')
    expect((wrapper.find('[data-test="select-ancho-ticket"]').element as HTMLSelectElement).value).toBe('80mm')
    expect((wrapper.find('[data-test="input-impresora-termica"]').element as HTMLInputElement).value)
      .toBe('F_ELECT METRITO')
  })

  it('permite elegir cola detectada y guardar cambios en el backend', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: fiscalReal } as never)
    const put = vi.spyOn(api, 'put').mockResolvedValue({
      data: {
        ...fiscalReal,
        ancho_ticket: '58mm',
        impresora_termica: 'TICKET METRITO',
      },
    } as never)

    const wrapper = montar()
    await flushPromises()

    await wrapper.find('[data-test="select-ancho-ticket"]').setValue('58mm')
    await wrapper.find('[data-test="btn-cola-TICKET METRITO"]').trigger('click')
    await wrapper.find('[data-test="btn-guardar-config"]').trigger('click')
    await flushPromises()

    expect(put).toHaveBeenCalledWith('/configuracion/fiscal', expect.objectContaining({
      ruc: '10075148297',
      razon_social: 'RAFAILE ORUE RUTHERFORD LINCOLN',
      nombre_comercial: 'BOTICAS SAN JUAN',
      igv: 18,
      ancho_ticket: '58mm',
      impresora_termica: 'TICKET METRITO',
    }))
  })

  it('bloquea el guardado si el RUC tiene dígito verificador inválido', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: fiscalReal } as never)
    const put = vi.spyOn(api, 'put')

    const wrapper = montar()
    await flushPromises()

    await wrapper.find('[data-test="input-ruc"]').setValue('10075148296')
    expect(wrapper.find('[data-test="hint-ruc-invalido"]').exists()).toBe(true)

    await wrapper.find('[data-test="btn-guardar-config"]').trigger('click')
    await flushPromises()

    expect(put).not.toHaveBeenCalled()
    expect(wrapper.find('[data-test="error-fiscal"]').text()).toContain('RUC')
  })
})
