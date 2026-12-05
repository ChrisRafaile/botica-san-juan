import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import api from '@/services/api'
import { cadenaQrSunat, qrSunatDataUrl, type CamposQrSunat } from '../comprobante'
import QrComprobante from '../../components/QrComprobante.vue'

const boleta: CamposQrSunat = {
  ruc: '20123456789',
  tipo: '03',
  serie: 'B001',
  correlativo: '14',
  igv: '5.72',
  total: '37.5',
  fecha: '2026-12-05',
  tipo_doc_cliente: '1',
  num_doc_cliente: '45678912',
  hash: 'qXc9cW1dWQ3Rk2pT0aB+eFg=',
}

afterEach(() => vi.restoreAllMocks())

describe('cadena del QR SUNAT', () => {
  it('sigue el orden RUC|TIPO|SERIE|CORRELATIVO|IGV|TOTAL|FECHA|TIPO_DOC|NUM_DOC|HASH', () => {
    expect(cadenaQrSunat(boleta)).toBe(
      '20123456789|03|B001|00000014|5.72|37.50|2026-12-05|1|45678912|qXc9cW1dWQ3Rk2pT0aB+eFg=',
    )
  })

  it('sin firma ni cliente identificado termina en barra y declara guiones', () => {
    expect(cadenaQrSunat({ ...boleta, hash: '', tipo_doc_cliente: '', num_doc_cliente: '' }))
      .toBe('20123456789|03|B001|00000014|5.72|37.50|2026-12-05|-|-|')
  })

  it('una barra dentro de un campo no parte la cadena', () => {
    const cadena = cadenaQrSunat({ ...boleta, num_doc_cliente: '4567|8912' })
    expect(cadena.split('|')).toHaveLength(10)
    expect(cadena).toContain('|45678912|')
  })

  it('genera el PNG en el navegador, sin pedir nada a internet', async () => {
    const red = vi.spyOn(globalThis, 'fetch')
    const url = await qrSunatDataUrl(boleta)
    expect(url.startsWith('data:image/png;base64,')).toBe(true)
    expect(url.length).toBeGreaterThan(500)
    expect(red).not.toHaveBeenCalled()
  })
})

describe('QrComprobante', () => {
  it('pide los campos al servidor y dibuja el QR localmente', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { campos: boleta, numero: 'B001-00000014' } } as never)

    const wrapper = mount(QrComprobante, {
      props: { comprobanteId: 14 },
      global: { stubs: { Teleport: true } },
    })
    await vi.waitFor(() => expect(wrapper.find('[data-test="imagen-qr"]').exists()).toBe(true))
    await flushPromises()

    expect(get).toHaveBeenCalledWith('/facturacion/documentos/14/qr')
    expect(wrapper.find('[data-test="imagen-qr"]').attributes('src')).toMatch(/^data:image\/png;base64,/)
    expect(wrapper.find('[data-test="cadena-qr"]').text()).toBe(cadenaQrSunat(boleta))
    expect(wrapper.text()).toContain('B001-00000014')
  })

  it('si el servidor falla lo dice en pantalla', async () => {
    vi.spyOn(api, 'get').mockRejectedValue(new Error('500'))
    const wrapper = mount(QrComprobante, {
      props: { comprobanteId: 3 },
      global: { stubs: { Teleport: true } },
    })
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('No se pudo preparar')
  })
})
