import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import api from '@/services/api'
import ConfigMediosQr from '../components/ConfigMediosQr.vue'
import { cobrosConQr, type MediosQr } from '../services/mediosPagoQr'

const configurados: MediosQr = {
  yape: { imagen: 'https://pub-x.r2.dev/pagos/yape-abc.png', numero: '987654321', titular: 'Botica San Juan' },
  plin: { imagen: null, numero: '912345678', titular: null },
}

afterEach(() => vi.restoreAllMocks())

describe('cobrosConQr (panel Cobrar del POS)', () => {
  it('con Yape muestra su QR y el monto exacto', () => {
    expect(cobrosConQr({ medio: 'yape', monto: 37.5 }, configurados)).toEqual([{
      medio: 'yape',
      etiqueta: 'Yape',
      monto: 37.5,
      imagen: 'https://pub-x.r2.dev/pagos/yape-abc.png',
      numero: '987654321',
      titular: 'Botica San Juan',
    }])
  })

  it('efectivo o tarjeta no muestran QR', () => {
    expect(cobrosConQr({ medio: 'efectivo', monto: 10 }, configurados)).toEqual([])
    expect(cobrosConQr({ medio: 'tarjeta', monto: 10 }, configurados)).toEqual([])
  })

  it('pago dividido: cada billetera por su parte', () => {
    const cobros = cobrosConQr({ medio: 'efectivo', monto: 20, segundoMedio: 'plin', montoSegundo: 17.499 }, configurados)
    expect(cobros).toHaveLength(1)
    expect(cobros[0]).toMatchObject({ medio: 'plin', monto: 17.5, imagen: null, numero: '912345678' })

    const ambos = cobrosConQr({ medio: 'yape', monto: 10, segundoMedio: 'plin', montoSegundo: 5 }, configurados)
    expect(ambos.map(c => [c.medio, c.monto])).toEqual([['yape', 10], ['plin', 5]])
  })

  it('sin configuración igual dice el monto, sin imagen', () => {
    expect(cobrosConQr({ medio: 'plin', monto: 8 }, null)[0]).toMatchObject({ monto: 8, imagen: null, numero: '' })
  })
})

describe('ConfigMediosQr (Configuración)', () => {
  it('carga lo guardado y sube el QR de Yape como multipart', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: configurados } as never)
    const post = vi.spyOn(api, 'post').mockResolvedValue({ data: configurados } as never)
    vi.stubGlobal('URL', { ...URL, createObjectURL: () => 'blob:vista' })

    const wrapper = mount(ConfigMediosQr)
    await flushPromises()

    const yape = wrapper.find('[data-test="medio-yape"]')
    expect(yape.find('img').attributes('src')).toBe('https://pub-x.r2.dev/pagos/yape-abc.png')
    expect((yape.find('#numero-yape').element as HTMLInputElement).value).toBe('987654321')

    const archivo = new File([new Uint8Array([137, 80, 78, 71])], 'qr.png', { type: 'image/png' })
    const entrada = wrapper.find('[data-test="archivo-yape"]')
    Object.defineProperty(entrada.element, 'files', { value: [archivo], configurable: true })
    await entrada.trigger('change')
    await wrapper.find('#titular-yape').setValue('Botica San Juan EIRL')
    await wrapper.find('[data-test="guardar-yape"]').trigger('click')
    await flushPromises()

    expect(post).toHaveBeenCalledTimes(1)
    const [url, datos] = post.mock.calls[0]!
    expect(url).toBe('/configuracion/medios-qr/yape')
    expect((datos as FormData).get('imagen')).toBe(archivo)
    expect((datos as FormData).get('numero')).toBe('987654321')
    expect((datos as FormData).get('titular')).toBe('Botica San Juan EIRL')
    vi.unstubAllGlobals()
  })

  it('rechaza un archivo que no es imagen sin llamar al servidor', async () => {
    vi.spyOn(api, 'get').mockResolvedValue({ data: configurados } as never)
    const post = vi.spyOn(api, 'post')
    const wrapper = mount(ConfigMediosQr)
    await flushPromises()

    const entrada = wrapper.find('[data-test="archivo-plin"]')
    Object.defineProperty(entrada.element, 'files', { value: [new File(['x'], 'qr.pdf', { type: 'application/pdf' })], configurable: true })
    await entrada.trigger('change')

    expect(wrapper.find('[data-test="medio-plin"]').text()).toContain('PNG, JPG o WebP')
    expect(post).not.toHaveBeenCalled()
  })
})
