<script setup lang="ts">
/**
 * ConfigMediosQr · Sección de Configuración para los QR de Yape y Plin
 *
 * A diferencia del resto de la pantalla (que vive en el localStorage del
 * navegador), esto se guarda en el servidor y la imagen en el bucket: el
 * POS de cualquier equipo muestra el mismo QR.
 */
import { onMounted, reactive, ref } from 'vue'
import { QrCode, Save, Trash2, Upload } from 'lucide-vue-next'
import { urlDeMedia } from '@/utils/media'
import { useAdminToast } from '../composables/useAdminToast'
import { guardarMedioQr, MEDIOS_QR, obtenerMediosQr, type MedioQr, type MediosQr } from '../services/mediosPagoQr'

const { notifySuccess, notifyError } = useAdminToast()

const cargando = ref(true)
const guardando = ref<MedioQr | null>(null)
const errores = reactive<Record<MedioQr, Record<string, string>>>({ yape: {}, plin: {} })

const vacio = () => ({ imagen: null, numero: null, titular: null })
const guardado = ref<MediosQr>({ yape: vacio(), plin: vacio() })
const formulario = reactive<Record<MedioQr, { numero: string; titular: string; archivo: File | null; vista: string; quitar: boolean }>>({
  yape: { numero: '', titular: '', archivo: null, vista: '', quitar: false },
  plin: { numero: '', titular: '', archivo: null, vista: '', quitar: false },
})

const aplicar = (datos: MediosQr) => {
  guardado.value = datos
  for (const { valor } of MEDIOS_QR) {
    const f = formulario[valor]
    f.numero = datos[valor].numero ?? ''
    f.titular = datos[valor].titular ?? ''
    f.archivo = null
    f.quitar = false
    f.vista = urlDeMedia(datos[valor].imagen) ?? ''
  }
}

onMounted(async () => {
  try {
    aplicar(await obtenerMediosQr())
  } catch {
    notifyError('Yape y Plin', 'No se pudo leer la configuración de los QR.')
  } finally {
    cargando.value = false
  }
})

const elegirArchivo = (medio: MedioQr, evento: Event) => {
  const entrada = evento.target as HTMLInputElement
  const archivo = entrada.files?.[0]
  entrada.value = ''
  if (!archivo) return
  errores[medio] = {}
  if (!['image/png', 'image/jpeg', 'image/webp'].includes(archivo.type)) {
    errores[medio].imagen = 'Usa una imagen PNG, JPG o WebP.'
    return
  }
  if (archivo.size > 2 * 1024 * 1024) {
    errores[medio].imagen = 'La imagen no puede superar los 2 MB.'
    return
  }
  formulario[medio].archivo = archivo
  formulario[medio].quitar = false
  formulario[medio].vista = URL.createObjectURL(archivo)
}

const quitar = (medio: MedioQr) => {
  formulario[medio].archivo = null
  formulario[medio].quitar = true
  formulario[medio].vista = ''
}

const guardar = async (medio: MedioQr) => {
  guardando.value = medio
  errores[medio] = {}
  const f = formulario[medio]
  try {
    aplicar(await guardarMedioQr(medio, {
      numero: f.numero.trim(),
      titular: f.titular.trim(),
      imagen: f.archivo,
      quitarImagen: f.quitar,
    }))
    notifySuccess('Yape y Plin', `QR de ${medio === 'yape' ? 'Yape' : 'Plin'} guardado.`)
  } catch (error: unknown) {
    const respuesta = (error as { response?: { data?: { errors?: Record<string, string[]> } } }).response
    const lista = respuesta?.data?.errors
    if (lista) {
      for (const [campo, mensajes] of Object.entries(lista)) errores[medio][campo] = mensajes[0] ?? ''
    } else {
      notifyError('Yape y Plin', 'No se pudo guardar. Inténtalo de nuevo.')
    }
  } finally {
    guardando.value = null
  }
}
</script>

<template>
  <section
    class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80"
    data-test="config-medios-qr"
  >
    <h2 class="mb-1 flex items-center text-xl font-bold text-texto-primario">
      <QrCode class="mr-2 h-6 w-6 text-texto-marca" /> QR de Yape y Plin
    </h2>
    <p class="mb-4 text-sm text-texto-secundario">
      Se muestran en el POS al cobrar con Yape o Plin, junto al monto exacto.
    </p>

    <p
      v-if="cargando"
      class="text-sm text-texto-terciario"
      role="status"
    >
      Cargando…
    </p>

    <div
      v-else
      class="grid gap-6 md:grid-cols-2"
    >
      <div
        v-for="medio in MEDIOS_QR"
        :key="medio.valor"
        class="space-y-3 rounded-xl border border-borde-sutil p-4"
        :data-test="`medio-${medio.valor}`"
      >
        <h3 class="font-semibold text-texto-primario">
          {{ medio.etiqueta }}
        </h3>

        <div class="flex items-start gap-4">
          <div class="flex h-36 w-36 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-dashed border-borde-base bg-white">
            <img
              v-if="formulario[medio.valor].vista"
              :src="formulario[medio.valor].vista"
              :alt="`QR de ${medio.etiqueta}`"
              class="h-full w-full object-contain"
              @error="formulario[medio.valor].vista = ''"
            />
            <QrCode
              v-else
              class="h-10 w-10 text-texto-terciario"
            />
          </div>
          <div class="flex flex-col gap-2">
            <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-borde-base px-3 py-2 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva">
              <Upload class="h-4 w-4" />
              Subir QR
              <input
                type="file"
                accept="image/png,image/jpeg,image/webp"
                class="sr-only"
                :data-test="`archivo-${medio.valor}`"
                @change="elegirArchivo(medio.valor, $event)"
              />
            </label>
            <button
              v-if="formulario[medio.valor].vista"
              type="button"
              class="inline-flex items-center gap-2 rounded-lg px-3 py-2 text-sm text-peligro-700 hover:bg-peligro-50"
              @click="quitar(medio.valor)"
            >
              <Trash2 class="h-4 w-4" />
              Quitar
            </button>
          </div>
        </div>
        <p
          v-if="errores[medio.valor].imagen"
          class="text-xs text-peligro-600"
        >
          {{ errores[medio.valor].imagen }}
        </p>

        <div>
          <label
            :for="`numero-${medio.valor}`"
            class="mb-1 block text-sm font-medium text-texto-secundario"
          >Número</label>
          <input
            :id="`numero-${medio.valor}`"
            v-model="formulario[medio.valor].numero"
            inputmode="numeric"
            maxlength="9"
            placeholder="987654321"
            class="w-full rounded-xl border border-borde-sutil px-4 py-2.5 outline-none focus:border-botica-500 focus:ring-4 focus:ring-botica-100"
          />
          <p
            v-if="errores[medio.valor].numero"
            class="mt-1 text-xs text-peligro-600"
          >
            {{ errores[medio.valor].numero }}
          </p>
        </div>
        <div>
          <label
            :for="`titular-${medio.valor}`"
            class="mb-1 block text-sm font-medium text-texto-secundario"
          >Titular</label>
          <input
            :id="`titular-${medio.valor}`"
            v-model="formulario[medio.valor].titular"
            maxlength="80"
            placeholder="Nombre que ve el cliente al pagar"
            class="w-full rounded-xl border border-borde-sutil px-4 py-2.5 outline-none focus:border-botica-500 focus:ring-4 focus:ring-botica-100"
          />
        </div>

        <div class="flex justify-end">
          <button
            type="button"
            class="inline-flex items-center gap-2 rounded-lg bg-botica-700 px-4 py-2 text-sm font-semibold text-white hover:bg-botica-800 disabled:opacity-50"
            :disabled="guardando !== null"
            :data-test="`guardar-${medio.valor}`"
            @click="guardar(medio.valor)"
          >
            <Save class="h-4 w-4" />
            {{ guardando === medio.valor ? 'Guardando…' : `Guardar ${medio.etiqueta}` }}
          </button>
        </div>
      </div>
    </div>
  </section>
</template>
