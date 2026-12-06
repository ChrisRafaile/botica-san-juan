import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

/**
 * El mismo POS corre en el navegador (Vercel) y en la app de escritorio.
 *
 * POR QUÉ EXISTE ESTA PRUEBA
 *
 * El error caro aquí es silencioso en los dos sentidos: que el navegador
 * intente cargar Tauri y la impresión reviente para todos los clientes web, o
 * que la caja de escritorio caiga sin avisar a `window.print()` y el cajero
 * vea un diálogo en vez de un ticket. Se comprueba que cada entorno toma su
 * camino y que los argumentos llegan a Rust con los nombres que espera.
 */

const { invoke } = vi.hoisted(() => ({ invoke: vi.fn() }))
vi.mock('@tauri-apps/api/core', () => ({ invoke }))

import {
  esEscritorio,
  imprimirTicketTermico,
  listarImpresoras,
  mensajeDeError,
  type TicketTermico,
} from '@/services/impresionNativa'

const ticket: TicketTermico = {
  ancho: '80mm',
  columnas: 48,
  lineas: [{ texto: 'BOTICA SAN JUAN', alineacion: 'centro', negrita: true }],
  qr: '20123456789|03|B001|1|0.00|10.00|2026-12-05|1|-|',
  pie: [{ texto: 'Gracias por su compra' }],
}

function simularEscritorio() {
  Object.defineProperty(window, '__TAURI_INTERNALS__', { value: {}, configurable: true })
}

function quitarEscritorio() {
  Reflect.deleteProperty(window, '__TAURI_INTERNALS__')
}

beforeEach(() => {
  invoke.mockReset()
})

afterEach(() => {
  quitarEscritorio()
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

describe('en el navegador', () => {
  it('no se considera escritorio', () => {
    expect(esEscritorio()).toBe(false)
  })

  it('lista vacía de impresoras sin tocar Tauri', async () => {
    await expect(listarImpresoras()).resolves.toEqual({ nombres: [], predeterminada: null })
    expect(invoke).not.toHaveBeenCalled()
  })

  it('imprime con window.print y no invoca comandos nativos', async () => {
    const imprimir = vi.spyOn(window, 'print').mockImplementation(() => {})

    await expect(imprimirTicketTermico(ticket, { impresora: 'TICKET METRITO' })).resolves.toBe('navegador')

    expect(imprimir).toHaveBeenCalledOnce()
    expect(invoke).not.toHaveBeenCalled()
  })

  it('con html imprime solo el ticket en un iframe oculto', async () => {
    const imprimirPagina = vi.spyOn(window, 'print').mockImplementation(() => {})
    const html = '<p>Ticket B001-1</p>'

    const promesa = imprimirTicketTermico(ticket, { html })

    const marco = document.querySelector('iframe')
    expect(marco).not.toBeNull()
    expect(marco!.srcdoc).toBe(html)
    expect(marco!.style.visibility).toBe('hidden')

    const imprimirMarco = vi.fn()
    Object.defineProperty(marco!, 'contentWindow', {
      value: { focus: vi.fn(), print: imprimirMarco },
      configurable: true,
    })
    marco!.dispatchEvent(new Event('load'))

    await expect(promesa).resolves.toBe('navegador')
    expect(imprimirMarco).toHaveBeenCalledOnce()
    expect(imprimirPagina).not.toHaveBeenCalled()
    expect(invoke).not.toHaveBeenCalled()
  })
})

describe('en la app de escritorio', () => {
  beforeEach(simularEscritorio)

  it('se detecta por __TAURI_INTERNALS__', () => {
    expect(esEscritorio()).toBe(true)
  })

  it('lista las impresoras del equipo', async () => {
    invoke.mockResolvedValue({ nombres: ['F_ELECT METRITO', 'TICKET METRITO'], predeterminada: null })

    await expect(listarImpresoras()).resolves.toEqual({
      nombres: ['F_ELECT METRITO', 'TICKET METRITO'],
      predeterminada: null,
    })
    expect(invoke).toHaveBeenCalledWith('listar_impresoras', undefined)
  })

  it('manda el ticket a Rust con la impresora elegida y sin diálogo', async () => {
    const imprimir = vi.spyOn(window, 'print').mockImplementation(() => {})
    invoke.mockResolvedValue(undefined)

    await expect(
      imprimirTicketTermico(ticket, { impresora: 'TICKET METRITO', html: '<p>no se usa</p>' }),
    ).resolves.toBe('nativo')

    expect(invoke).toHaveBeenCalledWith('imprimir_ticket_termico', {
      impresora: 'TICKET METRITO',
      ticket,
    })
    expect(imprimir).not.toHaveBeenCalled()
    expect(document.querySelector('iframe')).toBeNull()
  })

  it('sin impresora deja que Rust use la predeterminada', async () => {
    invoke.mockResolvedValue(undefined)

    await imprimirTicketTermico(ticket)

    expect(invoke).toHaveBeenCalledWith('imprimir_ticket_termico', { impresora: null, ticket })
  })

  it('propaga el error de Rust en vez de caer al diálogo del navegador', async () => {
    const imprimir = vi.spyOn(window, 'print').mockImplementation(() => {})
    invoke.mockRejectedValue('No hay una impresora predeterminada en este equipo.')

    await expect(imprimirTicketTermico(ticket)).rejects.toBe('No hay una impresora predeterminada en este equipo.')
    expect(imprimir).not.toHaveBeenCalled()
  })
  it('si la cola no está en este equipo avisa el error exacto y abre la vista de impresión', async () => {
    const motivo = "Impresora 'F_ELECT METRITO' no encontrada en este equipo. Instálala en Windows o elige otra en Configuración."
    invoke.mockRejectedValue(motivo)
    const avisos: string[] = []
    const armarHtml = vi.fn(async () => '<p>Ticket de respaldo</p>')

    const imprimirMarco = vi.fn()
    vi.spyOn(HTMLIFrameElement.prototype, 'contentWindow', 'get')
      .mockReturnValue({ focus: vi.fn(), print: imprimirMarco } as unknown as Window)

    const promesa = imprimirTicketTermico(ticket, {
      impresora: 'F_ELECT METRITO',
      html: armarHtml,
      alUsarRespaldo: (m) => avisos.push(m),
    })
    await vi.waitFor(() => expect(document.querySelector('iframe')).not.toBeNull())

    const marco = document.querySelector('iframe')!
    expect(marco.srcdoc).toBe('<p>Ticket de respaldo</p>')
    marco.dispatchEvent(new Event('load'))

    await expect(promesa).resolves.toBe('respaldo')
    expect(avisos).toEqual([motivo])
    expect(imprimirMarco).toHaveBeenCalledOnce()
  })

  it('si la ticketera responde no arma el HTML de respaldo', async () => {
    invoke.mockResolvedValue(undefined)
    const armarHtml = vi.fn(async () => '<p>no</p>')
    await expect(imprimirTicketTermico(ticket, { html: armarHtml })).resolves.toBe('nativo')
    expect(armarHtml).not.toHaveBeenCalled()
  })
})

describe('mensajeDeError', () => {
  it('lee el texto que rechaza invoke, un Error y una respuesta de la API', () => {
    expect(mensajeDeError("Impresora 'X' no encontrada en este equipo.")).toBe("Impresora 'X' no encontrada en este equipo.")
    expect(mensajeDeError(new Error('falló'))).toBe('falló')
    expect(mensajeDeError({ response: { data: { message: 'Sesión no encontrada' } } })).toBe('Sesión no encontrada')
    expect(mensajeDeError(null)).toBe('')
  })
})
