<script setup lang="ts">
/**
 * PhotoCapture · Foto del producto con la cámara, o con el selector del sistema
 * ---------------------------------------------------------------------------
 * Al montarse pide la cámara y muestra la vista previa sin pasos intermedios.
 * Si no hay cámara, el permiso se niega o el navegador no la ofrece, no se
 * bloquea: queda el respaldo `<input type="file" capture="environment">`, que
 * en un móvil abre la cámara nativa y en escritorio el selector de archivos.
 *
 * Los mensajes van en la propia interfaz; nunca un alert() del navegador.
 *
 * Nota para despliegue: la página tiene que servirse con
 * `Permissions-Policy: camera=(self)` (vercel.json). Con `camera=()` el
 * navegador rechaza getUserMedia sin preguntar siquiera.
 */
import { onMounted, onUnmounted, ref } from 'vue'
import { Camera, Check, ImagePlus, RotateCcw } from 'lucide-vue-next'

const props = withDefaults(defineProps<{
  width?: number
  height?: number
  quality?: number
  /** Arranca la cámara al montarse. */
  autoStart?: boolean
}>(), {
  width: 1280,
  height: 960,
  quality: 0.85,
  autoStart: true,
})

const emit = defineEmits<{
  photoCaptured: [photoData: string]
  error: [error: string]
}>()

type Estado = 'iniciando' | 'camara' | 'vista' | 'sin-camara'

const estado = ref<Estado>('iniciando')
const mensaje = ref('')
const listaParaCapturar = ref(false)
const foto = ref('')

const video = ref<HTMLVideoElement>()
const lienzo = ref<HTMLCanvasElement>()
const selector = ref<HTMLInputElement>()
let flujo: MediaStream | null = null

const detenerCamara = () => {
  flujo?.getTracks().forEach(pista => pista.stop())
  flujo = null
  if (video.value) video.value.srcObject = null
  listaParaCapturar.value = false
}

const explicarFallo = (err: unknown): string => {
  const nombre = err instanceof Error ? err.name : ''
  switch (nombre) {
    case 'NotAllowedError':
    case 'SecurityError':
      return 'No hay permiso para usar la cámara. Puedes permitirlo en el candado de la barra de direcciones, o elegir una foto.'
    case 'NotFoundError':
    case 'OverconstrainedError':
      return 'Este dispositivo no tiene una cámara disponible. Elige una foto de tus archivos.'
    case 'NotReadableError':
      return 'La cámara está en uso por otra aplicación. Ciérrala e inténtalo de nuevo, o elige una foto.'
    default:
      return 'No se pudo abrir la cámara. Elige una foto de tus archivos.'
  }
}

const iniciarCamara = async () => {
  detenerCamara()
  foto.value = ''
  mensaje.value = ''

  if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
    estado.value = 'sin-camara'
    mensaje.value = 'Este navegador no permite usar la cámara aquí. Elige una foto de tus archivos.'
    return
  }

  estado.value = 'iniciando'
  /* Primero la cámara trasera (la del producto); si no existe, cualquiera. */
  const intentos: MediaStreamConstraints[] = [
    { video: { facingMode: { ideal: 'environment' }, width: { ideal: props.width }, height: { ideal: props.height } }, audio: false },
    { video: true, audio: false },
  ]

  let ultimoError: unknown = null
  for (const restricciones of intentos) {
    try {
      flujo = await navigator.mediaDevices.getUserMedia(restricciones)
      break
    } catch (err) {
      ultimoError = err
      /* Un permiso negado no mejora probando otra configuración. */
      if (err instanceof Error && (err.name === 'NotAllowedError' || err.name === 'SecurityError')) break
    }
  }

  if (!flujo) {
    estado.value = 'sin-camara'
    mensaje.value = explicarFallo(ultimoError)
    emit('error', mensaje.value)
    return
  }

  estado.value = 'camara'
  if (video.value) {
    video.value.srcObject = flujo
    video.value.play().catch(() => { /* autoplay+muted ya la reproduce */ })
  }
}

const alCargarVideo = () => {
  listaParaCapturar.value = true
}

const capturar = () => {
  const v = video.value
  const c = lienzo.value
  if (!v || !c || !listaParaCapturar.value) return
  c.width = v.videoWidth
  c.height = v.videoHeight
  c.getContext('2d')?.drawImage(v, 0, 0, c.width, c.height)
  foto.value = c.toDataURL('image/jpeg', props.quality)
  detenerCamara()
  estado.value = 'vista'
}

const elegirArchivo = () => selector.value?.click()

const alElegirArchivo = (evento: Event) => {
  const entrada = evento.target as HTMLInputElement
  const archivo = entrada.files?.[0]
  entrada.value = ''
  if (!archivo) return
  if (!archivo.type.startsWith('image/')) {
    mensaje.value = 'El archivo elegido no es una imagen.'
    return
  }
  const lector = new FileReader()
  lector.onload = () => {
    foto.value = String(lector.result)
    detenerCamara()
    estado.value = 'vista'
  }
  lector.onerror = () => { mensaje.value = 'No se pudo leer la imagen elegida.' }
  lector.readAsDataURL(archivo)
}

const repetir = () => {
  foto.value = ''
  void iniciarCamara()
}

const confirmar = () => {
  emit('photoCaptured', foto.value)
  foto.value = ''
}

onMounted(() => {
  if (props.autoStart) void iniciarCamara()
  else estado.value = 'sin-camara'
})

onUnmounted(detenerCamara)

defineExpose({ iniciarCamara, detenerCamara })
</script>

<template>
  <div
    class="space-y-4"
    data-test="captura-foto"
  >
    <!-- Un solo <video>: siempre montado mientras no haya foto, para que el
         flujo tenga dónde pintarse en cuanto el permiso llega. -->
    <div
      v-show="estado === 'iniciando' || estado === 'camara'"
      class="relative overflow-hidden rounded-xl bg-neutro-950"
    >
      <video
        ref="video"
        autoplay
        playsinline
        muted
        class="aspect-[4/3] w-full object-cover"
        data-test="vista-camara"
        @loadedmetadata="alCargarVideo"
      ></video>
      <p
        v-if="estado === 'iniciando' || !listaParaCapturar"
        class="absolute inset-0 flex items-center justify-center text-sm text-white/80"
        role="status"
      >
        Abriendo la cámara…
      </p>
    </div>
    <canvas
      ref="lienzo"
      class="hidden"
    ></canvas>

    <img
      v-if="estado === 'vista' && foto"
      :src="foto"
      alt="Foto capturada del producto"
      class="aspect-[4/3] w-full rounded-xl bg-superficie-hundida object-contain"
      data-test="vista-foto"
    />

    <div
      v-if="estado === 'sin-camara'"
      class="flex aspect-[4/3] w-full flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-borde-base bg-superficie-hundida px-6 text-center"
    >
      <Camera class="h-8 w-8 text-texto-terciario" />
      <p class="text-sm text-texto-secundario">
        Usa la cámara de tu dispositivo o elige una foto guardada.
      </p>
    </div>

    <p
      v-if="mensaje"
      class="rounded-lg bg-alerta-50 px-3 py-2 text-sm text-alerta-700"
      role="alert"
      data-test="mensaje-camara"
    >
      {{ mensaje }}
    </p>

    <!-- Acciones en su propia fila, debajo del contenido: nada se superpone. -->
    <div class="flex flex-wrap items-center justify-end gap-2">
      <input
        ref="selector"
        type="file"
        accept="image/*"
        capture="environment"
        class="hidden"
        data-test="respaldo-archivo"
        @change="alElegirArchivo"
      />

      <template v-if="estado === 'vista'">
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-lg border border-borde-base px-4 py-2 text-sm font-medium text-texto-secundario transition-colors hover:bg-superficie-interactiva"
          @click="repetir"
        >
          <RotateCcw class="h-4 w-4" />
          Repetir
        </button>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-lg bg-botica-700 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-botica-800"
          data-test="confirmar-foto"
          @click="confirmar"
        >
          <Check class="h-4 w-4" />
          Usar esta foto
        </button>
      </template>

      <template v-else>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-lg border border-borde-base px-4 py-2 text-sm font-medium text-texto-secundario transition-colors hover:bg-superficie-interactiva"
          data-test="elegir-archivo"
          @click="elegirArchivo"
        >
          <ImagePlus class="h-4 w-4" />
          {{ estado === 'sin-camara' ? 'Abrir cámara o elegir foto' : 'Elegir de archivos' }}
        </button>
        <button
          v-if="estado === 'sin-camara' && mensaje"
          type="button"
          class="inline-flex items-center gap-2 rounded-lg border border-borde-base px-4 py-2 text-sm font-medium text-texto-secundario transition-colors hover:bg-superficie-interactiva"
          @click="iniciarCamara"
        >
          <RotateCcw class="h-4 w-4" />
          Reintentar cámara
        </button>
        <button
          v-if="estado === 'camara'"
          type="button"
          class="inline-flex items-center gap-2 rounded-lg bg-botica-700 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-botica-800 disabled:cursor-not-allowed disabled:opacity-50"
          :disabled="!listaParaCapturar"
          data-test="capturar"
          @click="capturar"
        >
          <Camera class="h-4 w-4" />
          Capturar
        </button>
      </template>
    </div>
  </div>
</template>
