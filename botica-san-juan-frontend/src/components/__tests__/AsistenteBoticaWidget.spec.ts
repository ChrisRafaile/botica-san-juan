import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AsistenteBoticaWidget from '../AsistenteBoticaWidget.vue'
import { renderizarMarkdownSeguro } from '@/utils/markdownSeguro'
import api from '@/services/api'
import { createMemoryHistory, createRouter } from 'vue-router'
import { CHIPS_POR_DEFECTO, normalizarBloques } from '@/composables/useAsistente'

vi.mock('@/services/api', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}))

describe('AsistenteBoticaWidget (Bloque D)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('escapa HTML malicioso y formatea Markdown seguro', () => {
    const html = renderizarMarkdownSeguro(
      '**Amoxicilina 500mg** <script>alert(1)</script>\n- Stock: `25 uds`',
    )

    expect(html).toContain('<strong>Amoxicilina 500mg</strong>')
    expect(html).toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
    expect(html).not.toContain('<script>')
    expect(html).toContain('<ul')
    expect(html).toContain('<code')
  })

  it('muestra sugerencias distintas por rol y permite enviar y cerrar con Escape', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { habilitado: true } })
    vi.mocked(api.post).mockResolvedValue({
      data: { respuesta: 'Hay **25 unidades** de Amoxicilina.' },
    })

    const wrapperCliente = mount(AsistenteBoticaWidget, {
      props: { rol: 'cliente' },
    })
    await wrapperCliente.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    expect(wrapperCliente.text()).toContain('¿Tienen amoxicilina 500mg disponible?')
    expect(wrapperCliente.text()).not.toContain('¿Qué lotes vencen en los próximos 30 días?')

    const wrapperAdmin = mount(AsistenteBoticaWidget, {
      props: { rol: 'administrador' },
    })
    await wrapperAdmin.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    /* Sin chips del servidor, el personal ve los atajos por defecto. */
    expect(wrapperAdmin.text()).toContain('Lotes por vencer (30 días)')

    await wrapperAdmin.find('input[aria-label="Mensaje para el asistente"]').setValue('Stock de amoxicilina')
    await wrapperAdmin.find('form').trigger('submit.prevent')
    await flushPromises()

    expect(api.post).toHaveBeenCalledWith(
      '/asistente/mensajes',
      { mensaje: 'Stock de amoxicilina', historial: [] },
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    )
    expect(wrapperAdmin.text()).toContain('Hay 25 unidades de Amoxicilina.')

    await wrapperAdmin.trigger('keydown', { key: 'Escape' })
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()

    expect(wrapperAdmin.find('[role="dialog"]').exists()).toBe(false)

    wrapperCliente.unmount()
    wrapperAdmin.unmount()
  })

  it('muestra estado deshabilitado cuando el servidor no tiene claves configuradas', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { habilitado: false } })

    const wrapper = mount(AsistenteBoticaWidget, {
      props: { rol: 'cliente' },
    })
    await wrapper.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('El asistente está deshabilitado')
    const input = wrapper.find('input[aria-label="Mensaje para el asistente"]')
    expect((input.element as HTMLInputElement).disabled).toBe(true)

    wrapper.unmount()
  })

  it('muestra adjuntar Excel/CSV solo para administrador y permite previsualizar, confirmar y cancelar', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { habilitado: true } })

    const wrapperCliente = mount(AsistenteBoticaWidget, { props: { rol: 'cliente' } })
    await wrapperCliente.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()
    expect(wrapperCliente.find('button[aria-label="Adjuntar archivo Excel o CSV"]').exists()).toBe(false)
    wrapperCliente.unmount()

    const wrapperQf = mount(AsistenteBoticaWidget, { props: { rol: 'farmaceutico' } })
    await wrapperQf.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()
    expect(wrapperQf.find('button[aria-label="Adjuntar archivo Excel o CSV"]').exists()).toBe(false)
    wrapperQf.unmount()

    vi.mocked(api.post)
      .mockResolvedValueOnce({
        data: {
          formato: 'csv',
          token_confirmacion: 'tok-abc-123',
          expira_en_minutos: 15,
          resumen: {
            total_filas: 2,
            validas: 2,
            con_errores: 0,
            duplicados: 0,
            advertencias: 1,
          },
          filas_validas: [],
          duplicados: [],
          advertencias: [{ fila: 2, mensaje: 'Lote próximo a vencer' }],
          errores: [],
        },
      })
      .mockResolvedValueOnce({
        data: {
          message: 'Importación confirmada',
          resultado: {
            filas_procesadas: 2,
            productos_creados: 1,
            productos_actualizados: 1,
            lotes_creados: 2,
            lotes_actualizados: 0,
            unidades_ingresadas: 80,
            evento_id: 99,
          },
        },
      })

    const wrapperAdmin = mount(AsistenteBoticaWidget, { props: { rol: 'administrador' } })
    await wrapperAdmin.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    expect(wrapperAdmin.find('button[aria-label="Adjuntar archivo Excel o CSV"]').exists()).toBe(true)

    const fileInput = wrapperAdmin.find('input[type="file"]')
    const archivo = new File(['producto,lote\nAmoxicilina,L1'], 'reposicion.csv', { type: 'text/csv' })
    Object.defineProperty(fileInput.element, 'files', { value: [archivo], configurable: true })
    await fileInput.trigger('change')
    await flushPromises()

    expect(api.post).toHaveBeenNthCalledWith(
      1,
      '/asistente/importaciones/previsualizar',
      expect.any(FormData),
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    )
    expect(wrapperAdmin.text()).toContain('reposicion.csv')
    expect(wrapperAdmin.text()).toContain('Confirmar importación')

    const btnConfirmar = wrapperAdmin.findAll('button').find((b) => b.text().includes('Confirmar importación'))
    expect(btnConfirmar).toBeDefined()
    await btnConfirmar!.trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenNthCalledWith(
      2,
      '/asistente/importaciones/confirmar',
      { token_confirmacion: 'tok-abc-123' },
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    )
    expect(wrapperAdmin.text()).toContain('Importación confirmada:')
    expect(wrapperAdmin.text()).toContain('80 unidades ingresadas')
    expect(wrapperAdmin.find('[aria-label="Previsualización de importación"]').exists()).toBe(false)

    // Segundo archivo para probar Cancelar
    vi.mocked(api.post)
      .mockResolvedValueOnce({
        data: {
          formato: 'xlsx',
          token_confirmacion: 'tok-cancel-456',
          expira_en_minutos: 15,
          resumen: { total_filas: 1, validas: 1, con_errores: 0, duplicados: 0, advertencias: 0 },
          filas_validas: [],
          duplicados: [],
          advertencias: [],
          errores: [],
        },
      })
      .mockResolvedValueOnce({ data: { cancelado: true } })

    const archivo2 = new File(['PK'], 'lote.xlsx', {
      type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    })
    Object.defineProperty(fileInput.element, 'files', { value: [archivo2], configurable: true })
    await fileInput.trigger('change')
    await flushPromises()

    const btnCancelar = wrapperAdmin.findAll('button').find((b) => b.text().trim() === 'Cancelar')
    await btnCancelar!.trigger('click')
    await flushPromises()

    expect(api.post).toHaveBeenLastCalledWith('/asistente/importaciones/cancelar', {
      token_confirmacion: 'tok-cancel-456',
    })
    expect(wrapperAdmin.find('[aria-label="Previsualización de importación"]').exists()).toBe(false)

    wrapperAdmin.unmount()
  })
})

describe('AsistenteBoticaWidget: bloques, sugerencias y chips', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  function crearRouter() {
    return createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: { template: '<p>Inicio</p>' } },
        { path: '/admin/billing', component: { template: '<p>Facturación</p>' } },
      ],
    })
  }

  it('usa los chips por defecto del personal y siempre muestra el aviso del químico farmacéutico', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { habilitado: true } })
    const w = mount(AsistenteBoticaWidget, { props: { rol: 'administrador' } })
    await w.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    const chips = w.findAll('[data-prueba="chip-asistente"]').map((c) => c.text())
    expect(chips).toEqual(CHIPS_POR_DEFECTO.map((c) => c.etiqueta))
    expect(chips).toContain('Envíos SUNAT pendientes')
    expect(chips).toContain('¿Cómo escaneo un código?')
    expect(w.find('[data-prueba="aviso-asistente"]').text()).toContain('No reemplaza la orientación del químico farmacéutico ni emite diagnósticos ni recetas')
    w.unmount()
  })

  it('usa los chips contextuales que manda /asistente/estado y envía su consulta', async () => {
    vi.mocked(api.get).mockResolvedValue({
      data: { habilitado: true, chips: [{ etiqueta: 'Caja de hoy', consulta: '¿Cómo va la caja de hoy?' }, { etiqueta: '' }] },
    })
    vi.mocked(api.post).mockResolvedValue({ data: { respuesta: 'Todo en orden.' } })
    const w = mount(AsistenteBoticaWidget, { props: { rol: 'administrador' } })
    await w.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    const chips = w.findAll('[data-prueba="chip-asistente"]')
    expect(chips.map((c) => c.text())).toEqual(['Caja de hoy'])
    await chips[0]!.trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith(
      '/asistente/mensajes',
      { mensaje: '¿Cómo va la caja de hoy?', historial: [] },
      expect.anything(),
    )
    /* El aviso sigue visible con la conversación en curso. */
    expect(w.find('[data-prueba="aviso-asistente"]').exists()).toBe(true)
    w.unmount()
  })

  it('pinta tabla, lista y enlaces internos como texto y ofrece las sugerencias como chips', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { habilitado: true } })
    vi.mocked(api.post).mockResolvedValueOnce({
      data: {
        respuesta: 'Hay **3** envíos pendientes.',
        bloques: [
          { tipo: 'tabla', titulo: 'Pendientes', columnas: ['Serie', 'Total'], filas: [['B001-15', 'S/ 12.00'], ['B001-16', '<img src=x onerror=alert(1)>']] },
          { tipo: 'lista', titulo: 'Qué hacer', items: ['Revisa el certificado', 'Reintenta el envío'] },
          { tipo: 'enlaces', items: [{ texto: 'Ir a facturación', ruta: '/admin/billing' }, { texto: 'Malo', ruta: 'javascript:alert(1)' }, { texto: 'Externo', ruta: '//otro.sitio' }] },
          { tipo: 'desconocido', items: ['x'] },
        ],
        sugerencias: ['Reintentar envíos', 'Ver boletas de hoy'],
      },
    })
    const router = crearRouter()
    await router.push('/')
    const w = mount(AsistenteBoticaWidget, { props: { rol: 'administrador' }, global: { plugins: [router] } })
    await w.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    await w.find('input[aria-label="Mensaje para el asistente"]').setValue('Envíos SUNAT pendientes')
    await w.find('form').trigger('submit.prevent')
    await flushPromises()

    const tabla = w.find('[data-prueba="bloque-tabla"]')
    expect(tabla.find('caption').text()).toBe('Pendientes')
    expect(tabla.findAll('th').map((th) => th.text())).toEqual(['Serie', 'Total'])
    expect(tabla.findAll('tbody tr')).toHaveLength(2)
    /* El contenido del servidor se muestra como texto, no como HTML. */
    expect(tabla.find('img').exists()).toBe(false)
    expect(tabla.text()).toContain('<img src=x onerror=alert(1)>')

    const lista = w.find('[data-prueba="bloque-lista"]')
    expect(lista.findAll('li').map((li) => li.text())).toEqual(['Revisa el certificado', 'Reintenta el envío'])

    const enlaces = w.find('[data-prueba="bloque-enlaces"]').findAll('a')
    expect(enlaces).toHaveLength(1)
    expect(enlaces[0]!.attributes('href')).toBe('/admin/billing')
    expect(w.findAll('[data-prueba^="bloque-"]')).toHaveLength(3)

    const sugerencias = w.findAll('[data-prueba="sugerencia-asistente"]')
    expect(sugerencias.map((s) => s.text())).toEqual(['Reintentar envíos', 'Ver boletas de hoy'])

    vi.mocked(api.post).mockResolvedValueOnce({ data: { respuesta: 'Listo.' } })
    await sugerencias[0]!.trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenLastCalledWith(
      '/asistente/mensajes',
      expect.objectContaining({ mensaje: 'Reintentar envíos' }),
      expect.anything(),
    )
    /* Las sugerencias son de la última respuesta: la nueva no trae. */
    expect(w.findAll('[data-prueba="sugerencia-asistente"]')).toHaveLength(0)

    /* El enlace interno navega con el router y cierra el panel. */
    await w.find('[data-prueba="bloque-enlaces"] a').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/admin/billing')
    w.unmount()
  })

  it('normalizarBloques descarta bloques vacíos o mal formados', () => {
    expect(normalizarBloques(null)).toEqual([])
    expect(normalizarBloques([{ tipo: 'lista', items: [] }, { tipo: 'tabla', columnas: ['A'], filas: [] }])).toEqual([])
    expect(normalizarBloques([{ tipo: 'tabla', columnas: ['A', 'B'], filas: [[1, null, 'extra']] }])).toEqual([
      { tipo: 'tabla', titulo: undefined, columnas: ['A', 'B'], filas: [['1', '']] },
    ])
  })

  it('solo acepta enlaces internos: ni protocolo, ni «//», ni barra invertida', () => {
    const enlaces = (ruta: string) => normalizarBloques([{ tipo: 'enlaces', items: [{ texto: 'Ir', ruta }] }])
    expect(enlaces('/admin/caja')).toEqual([{ tipo: 'enlaces', items: [{ texto: 'Ir', ruta: '/admin/caja' }] }])
    expect(enlaces('javascript:alert(1)')).toEqual([])
    expect(enlaces('https://otro.sitio')).toEqual([])
    expect(enlaces('//otro.sitio')).toEqual([])
    expect(enlaces('/\\otro.sitio')).toEqual([])
    expect(enlaces('/admin\\..\\x')).toEqual([])
  })

  it('sin IA configurada el personal puede escribir y usar chips; un 503 muestra un aviso amable', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { habilitado: false } })
    vi.mocked(api.post).mockResolvedValueOnce({
      data: { respuesta: 'Hay 2 lotes por vencer.', bloques: [], sugerencias: [] },
    })
    const w = mount(AsistenteBoticaWidget, { props: { rol: 'farmaceutico' } })
    await w.find('button[aria-label="Abrir asistente de botica"]').trigger('click')
    await flushPromises()

    expect(w.text()).not.toContain('El asistente está deshabilitado')
    expect(w.find('[data-prueba="aviso-sin-ia"]').exists()).toBe(true)
    const input = w.find<HTMLInputElement>('input[aria-label="Mensaje para el asistente"]')
    expect(input.element.disabled).toBe(false)

    const chip = w.findAll('[data-prueba="chip-asistente"]').find((c) => c.text() === 'Lotes por vencer (30 días)')
    await chip!.trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith(
      '/asistente/mensajes',
      expect.objectContaining({ mensaje: '¿Qué lotes vencen en los próximos 30 días?' }),
      expect.anything(),
    )
    expect(w.text()).toContain('Hay 2 lotes por vencer.')

    vi.mocked(api.post).mockRejectedValueOnce({ response: { status: 503, data: { message: 'Sin proveedor' } } })
    await input.setValue('Escríbeme un poema')
    await w.find('form').trigger('submit.prevent')
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('consulta operativa')
    /* El chat sigue disponible para el personal. */
    expect(input.element.disabled).toBe(false)
    w.unmount()
  })
})
