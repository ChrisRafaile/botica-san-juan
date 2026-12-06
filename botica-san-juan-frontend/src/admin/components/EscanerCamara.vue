<script setup lang="ts">
/**
 * EscanerCamara · Lee un código de barras con la webcam.
 *
 * Sirve para probar el escaneo sin lector USB y para la laptop del dueño.
 * Analiza la vista previa unas siete veces por segundo con `BarcodeDetector`
 * o, donde no existe (Windows), con ZXing (ver `decodificadorCodigos`). Si la
 * cámara no está disponible, se puede leer el código desde una foto.
 */
import { nextTick, onUnmounted, ref, watch } from 'vue'
import { Camera, ImageUp, X } from 'lucide-vue-next'
import { crearDecodificador, type Decodificador } from '../utils/decodificadorCodigos'

const props = defineProps<{ abierto: boolean; titulo?: string }>()
const emit = defineEmits<{ leido: [codigo: string]; close: [] }>()

const video = ref<HTMLVideoElement | null>(null)
const estado = ref<'iniciando' | 'escaneando' | 'error'>('iniciando')
const mensajeError = ref('')
const motor = ref<Decodificador['motor'] | null>(null)

let flujo: MediaStream | null = null
let decodificador: Decodificador | null = null
let temporizador: number | null = null
let analizando = false
let activo = false

const PAUSA_MS = 150

function detener(): void {
  activo = false
  if (temporizador !== null) window.clearTimeout(temporizador)
  temporizador = null
  flujo?.getTracks().forEach((pista) => pista.stop())
  flujo = null
  if (video.value) video.value.srcObject = null
}

function mensajeDeError(error: unknown): string {
  const nombre = error instanceof Error ? error.name : ''
  if (nombre === 'NotAllowedError' || nombre === 'SecurityError') {
    return 'No hay permiso para usar la cámara. Actívalo en la configuración del navegador o de Windows.'
  }
  if (nombre === 'NotFoundError' || nombre === 'OverconstrainedError') return 'No se encontró ninguna cámara en este equipo.'
  if (nombre === 'NotReadableError') return 'La cámara está ocupada por otra aplicación. Ciérrala y vuelve a intentarlo.'
  return 'No se pudo abrir la cámara.'
}

function entregar(codigo: string): void {
  detener()
  emit('leido', codigo)
}

async function analizar(): Promise<void> {
  if (!activo || analizando || !decodificador || !video.value) return
  analizando = true
  try {
    if (video.value.readyState >= 2) {
      const codigo = await decodificador.leer(video.value)
      if (codigo && activo) {
        entregar(codigo)
        return
      }
    }
  } finally {
    analizando = false
  }
  if (activo) temporizador = window.setTimeout(analizar, PAUSA_MS)
}

async function iniciar(): Promise<void> {
  estado.value = 'iniciando'
  mensajeError.value = ''
  activo = true

  try {
    decodificador ??= await crearDecodificador()
    motor.value = decodificador.motor

    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      throw Object.assign(new Error('sin cámara'), { name: 'NotFoundError' })
    }

    flujo = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
      audio: false,
    })
    if (!activo) {
      detener()
      return
    }

    await nextTick()
    if (!video.value) return
    video.value.srcObject = flujo
    await video.value.play()

    estado.value = 'escaneando'
    analizar()
  } catch (error) {
    detener()
    estado.value = 'error'
    mensajeError.value = mensajeDeError(error)
  }
}

/** Respaldo sin cámara: leer el código de una foto del envase. */
async function leerFoto(evento: Event): Promise<void> {
  const archivo = (evento.target as HTMLInputElement).files?.[0]
  ;(evento.target as HTMLInputElement).value = ''
  if (!archivo) return

  const url = URL.createObjectURL(archivo)
  try {
    const imagen = new Image()
    imagen.src = url
    await imagen.decode()
    decodificador ??= await crearDecodificador()
    const codigo = await decodificador.leer(imagen)
    if (codigo) entregar(codigo)
    else {
      estado.value = 'error'
      mensajeError.value = 'No se encontró un código de barras en la foto. Prueba con una más cercana y nítida.'
    }
  } catch {
    estado.value = 'error'
    mensajeError.value = 'No se pudo leer la foto.'
  } finally {
    URL.revokeObjectURL(url)
  }
}

function cerrar(): void {
  detener()
  emit('close')
}

watch(
  () => props.abierto,
  (abierto) => (abierto ? iniciar() : detener()),
  { immediate: true },
)

onUnmounted(detener)
</script>

<template>
  <Teleport to="body">
    <div
      v-if="props.abierto"
      class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 p-4 backdrop-blur-sm"
      role="dialog"
      aria-modal="true"
      aria-labelledby="titulo-escaner"
      data-prueba="escaner-camara"
      @click.self="cerrar"
      @keydown.esc="cerrar"
    >
      <div class="w-full max-w-md rounded-2xl bg-superficie-elevada p-5 shadow-2xl">
        <div class="mb-3 flex items-center justify-between">
          <h3
            id="titulo-escaner"
            class="flex items-center gap-2 text-lg font-semibold text-texto-primario"
          >
            <Camera class="size-5" />
            {{ props.titulo ?? 'Escanear con cámara' }}
          </h3>
          <button
            type="button"
            class="rounded-lg p-1 hover:bg-superficie-interactiva"
            aria-label="Cerrar"
            @click="cerrar"
          >
            <X class="size-5 text-texto-terciario" />
          </button>
        </div>

        <div class="relative aspect-video overflow-hidden rounded-xl bg-neutro-950">
          <video
            ref="video"
            class="size-full object-cover"
            muted
            playsinline
            autoplay
          />
          <div
            v-if="estado === 'escaneando'"
            class="pointer-events-none absolute inset-x-8 top-1/2 h-0.5 -translate-y-1/2 bg-peligro-500/80 shadow-[0_0_8px_2px] shadow-peligro-500/50"
            aria-hidden="true"
          />
          <p
            v-if="estado === 'iniciando'"
            class="absolute inset-0 flex items-center justify-center text-sm text-white/80"
            role="status"
          >
            Abriendo la cámara…
          </p>
        </div>

        <p
          v-if="estado === 'escaneando'"
          class="mt-3 text-center text-sm text-texto-secundario"
          role="status"
        >
          Acerca el código de barras a la cámara, a lo ancho de la línea roja.
        </p>
        <p
          v-if="estado === 'error'"
          class="mt-3 rounded-lg bg-peligro-50 px-3 py-2 text-sm text-peligro-700"
          role="alert"
        >
          {{ mensajeError }}
        </p>

        <div class="mt-4 flex items-center justify-between gap-2">
          <span class="text-xs text-texto-terciario">
            {{ motor === 'nativo' ? 'Lector nativo del navegador' : motor === 'zxing' ? 'Lector ZXing' : '' }}
          </span>
          <div class="flex gap-2">
            <button
              v-if="estado === 'error'"
              type="button"
              class="rounded-lg border border-borde-base px-3 py-2 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva"
              @click="iniciar"
            >
              Reintentar
            </button>
            <label
              class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-borde-base px-3 py-2 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva"
            >
              <ImageUp class="size-4" />
              Desde foto
              <input
                type="file"
                accept="image/*"
                class="sr-only"
                @change="leerFoto"
              />
            </label>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>
