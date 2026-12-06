import { describe, expect, it, vi } from 'vitest'
import { crearDetectorLector } from '../useLectorCodigoBarras'

/** Evento de teclado con marca de tiempo controlada y objetivo opcional. */
function tecla(key: string, t: number, objetivo: EventTarget = document.body): KeyboardEvent {
  const evento = new KeyboardEvent('keydown', { key, cancelable: true })
  Object.defineProperty(evento, 'timeStamp', { value: t })
  Object.defineProperty(evento, 'target', { value: objetivo })
  return evento
}

/** Simula lo que «teclea» un lector o una persona: caracteres y Enter. */
type Manejador = ReturnType<typeof crearDetectorLector>['manejar']

function teclear(manejar: Manejador, texto: string, pausa: number, objetivo?: EventTarget) {
  let t = 1000
  for (const c of texto) {
    manejar(tecla(c, t, objetivo))
    t += pausa
  }
  const enter = tecla('Enter', t, objetivo)
  manejar(enter)
  return enter
}

describe('detector de lector de código de barras', () => {
  it('reconoce una ráfaga rápida terminada en Enter y se queda con el Enter', () => {
    const alLeer = vi.fn()
    const { manejar } = crearDetectorLector(alLeer)

    const enter = teclear(manejar, '7750182000123', 8)

    expect(alLeer).toHaveBeenCalledWith('7750182000123', { campo: null })
    expect(enter.defaultPrevented).toBe(true)
  })

  it('ignora lo que una persona escribe a velocidad normal', () => {
    const alLeer = vi.fn()
    const { manejar } = crearDetectorLector(alLeer)

    const enter = teclear(manejar, '7750182000123', 120)

    expect(alLeer).not.toHaveBeenCalled()
    expect(enter.defaultPrevented).toBe(false)
  })

  it('no actúa dentro de un campo de texto que no lo pide', () => {
    const alLeer = vi.fn()
    const { manejar } = crearDetectorLector(alLeer)
    const campo = document.createElement('input')

    teclear(manejar, '7750182000123', 5, campo)
    teclear(manejar, 'notas rapidas', 5, document.createElement('textarea'))

    expect(alLeer).not.toHaveBeenCalled()
  })

  it('sí lee en un campo marcado con data-lector-codigo y lo informa', () => {
    const alLeer = vi.fn()
    const { manejar } = crearDetectorLector(alLeer)
    const buscador = document.createElement('input')
    buscador.setAttribute('data-lector-codigo', '')

    teclear(manejar, '7750182000123', 5, buscador)

    expect(alLeer).toHaveBeenCalledWith('7750182000123', { campo: buscador })
  })

  it('descarta ráfagas más cortas que el mínimo y respeta «activo»', () => {
    const alLeer = vi.fn()
    let activo = true
    const { manejar } = crearDetectorLector(alLeer, { activo: () => activo })

    teclear(manejar, '12', 5)
    activo = false
    teclear(manejar, '7750182000123', 5)

    expect(alLeer).not.toHaveBeenCalled()
  })

  it('una pausa larga a mitad reinicia la lectura', () => {
    const alLeer = vi.fn()
    const { manejar } = crearDetectorLector(alLeer)

    manejar(tecla('9', 0))
    manejar(tecla('9', 5))
    // 500 ms después empieza la ráfaga real del lector.
    for (const [i, c] of [...'77501820'].entries()) manejar(tecla(c, 505 + i * 6))
    manejar(tecla('Enter', 560))

    expect(alLeer).toHaveBeenCalledWith('77501820', { campo: null })
  })

  it('las teclas modificadoras entre caracteres no cortan un Code 128 con letras', () => {
    const alLeer = vi.fn()
    const { manejar } = crearDetectorLector(alLeer)

    manejar(tecla('Shift', 0))
    manejar(tecla('A', 4))
    manejar(tecla('B', 8))
    manejar(tecla('-', 12))
    manejar(tecla('1', 16))
    manejar(tecla('Enter', 20))

    expect(alLeer).toHaveBeenCalledWith('AB-1', { campo: null })
  })
})
