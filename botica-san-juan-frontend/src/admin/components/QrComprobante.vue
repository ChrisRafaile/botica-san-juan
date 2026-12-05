<script setup lang="ts">
/**
 * QrComprobante · Modal con el código QR SUNAT de un comprobante
 *
 * Pide los campos al servidor y dibuja el QR aquí mismo (ver
 * `qrSunatDataUrl`): no depende de ningún generador de QR en internet.
 * Se puede imprimir tal cual desde el modal.
 */
import { ref, watch } from 'vue'
import { Printer, X } from 'lucide-vue-next'
import api from '@/services/api'
import { cadenaQrSunat, qrSunatDataUrl, type CamposQrSunat } from '../utils/comprobante'

const props = defineProps<{
  /** id del comprobante; null cierra el modal. */
  comprobanteId: number | null
}>()

const emit = defineEmits<{ close: [] }>()

const cargando = ref(false)
const error = ref('')
const imagen = ref('')
const cadena = ref('')
const numero = ref('')

watch(
  () => props.comprobanteId,
  async (id) => {
    imagen.value = ''
    cadena.value = ''
    error.value = ''
    if (id === null) return
    cargando.value = true
    try {
      const { data } = await api.get<{ campos: CamposQrSunat; numero: string }>(`/facturacion/documentos/${id}/qr`)
      numero.value = data.numero
      cadena.value = cadenaQrSunat(data.campos)
      imagen.value = await qrSunatDataUrl(data.campos, 260)
    } catch {
      error.value = 'No se pudo preparar el código QR de este comprobante.'
    } finally {
      cargando.value = false
    }
  },
  { immediate: true },
)

const imprimir = () => window.print()
</script>

<template>
  <Teleport to="body">
    <div
      v-if="props.comprobanteId !== null"
      class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 p-4 backdrop-blur-sm"
      role="dialog"
      aria-modal="true"
      aria-labelledby="titulo-qr"
      @click.self="emit('close')"
    >
      <div class="qr-comprobante w-full max-w-sm rounded-2xl bg-superficie-elevada p-6 shadow-2xl">
        <div class="mb-4 flex items-center justify-between">
          <h3
            id="titulo-qr"
            class="text-lg font-semibold text-texto-primario"
          >
            QR SUNAT {{ numero }}
          </h3>
          <button
            type="button"
            class="rounded-lg p-1 hover:bg-superficie-interactiva print:hidden"
            aria-label="Cerrar"
            @click="emit('close')"
          >
            <X class="h-5 w-5 text-texto-terciario" />
          </button>
        </div>

        <p
          v-if="cargando"
          class="py-10 text-center text-sm text-texto-secundario"
          role="status"
        >
          Generando código QR…
        </p>
        <p
          v-else-if="error"
          class="rounded-lg bg-peligro-50 px-3 py-2 text-sm text-peligro-700"
          role="alert"
        >
          {{ error }}
        </p>
        <template v-else-if="imagen">
          <img
            :src="imagen"
            :alt="`Código QR del comprobante ${numero}`"
            class="mx-auto h-56 w-56 rounded-lg bg-white p-2"
            data-test="imagen-qr"
          />
          <p
            class="mt-3 break-all text-center font-mono text-[11px] text-texto-terciario"
            data-test="cadena-qr"
          >
            {{ cadena }}
          </p>
          <div class="mt-4 flex justify-end print:hidden">
            <button
              type="button"
              class="inline-flex items-center gap-2 rounded-lg border border-borde-base px-4 py-2 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva"
              @click="imprimir"
            >
              <Printer class="h-4 w-4" />
              Imprimir
            </button>
          </div>
        </template>
      </div>
    </div>
  </Teleport>
</template>

<style>
@media print {
  body * { visibility: hidden; }
  .qr-comprobante, .qr-comprobante * { visibility: visible; }
  .qr-comprobante { position: absolute; inset: 0 auto auto 0; box-shadow: none; }
}
</style>
