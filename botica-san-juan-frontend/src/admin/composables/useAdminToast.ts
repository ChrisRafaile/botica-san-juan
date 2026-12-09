import { readonly, ref } from 'vue'

export type AdminToastType = 'success' | 'error' | 'info'

export interface AccionToast {
  etiqueta: string
  accion: () => void | Promise<void>
}

export interface AdminToast {
  id: number
  title: string
  message?: string
  type: AdminToastType
  /** Botones bajo el mensaje (p. ej. «Abrir carpeta»). */
  acciones?: AccionToast[]
}

export interface OpcionesToast {
  acciones?: AccionToast[]
  /** Milisegundos visible; con acciones conviene más tiempo para alcanzar a pulsar. */
  duracionMs?: number
}

const toasts = ref<AdminToast[]>([])
let counter = 1

const removeToast = (id: number) => {
  toasts.value = toasts.value.filter(toast => toast.id !== id)
}

const pushToast = (toast: Omit<AdminToast, 'id'>, durationMs = 3200) => {
  const id = counter++
  toasts.value.push({ ...toast, id })

  window.setTimeout(() => {
    removeToast(id)
  }, durationMs)
}

export const useAdminToast = () => {
  const conAcciones = (opciones?: OpcionesToast) =>
    opciones?.acciones?.length ? { acciones: opciones.acciones } : {}

  const notifySuccess = (title: string, message?: string, opciones?: OpcionesToast) => {
    pushToast({ title, message, type: 'success', ...conAcciones(opciones) }, opciones?.duracionMs ?? (opciones?.acciones?.length ? 12000 : 3200))
  }

  const notifyError = (title: string, message?: string, opciones?: OpcionesToast) => {
    pushToast({ title, message, type: 'error', ...conAcciones(opciones) }, opciones?.duracionMs ?? 4200)
  }

  const notifyInfo = (title: string, message?: string, opciones?: OpcionesToast) => {
    pushToast({ title, message, type: 'info', ...conAcciones(opciones) }, opciones?.duracionMs ?? (opciones?.acciones?.length ? 12000 : 3200))
  }

  return {
    toasts: readonly(toasts),
    notifySuccess,
    notifyError,
    notifyInfo,
    removeToast
  }
}
