<script setup lang="ts">
/**
 * Asistente de Botica (widget flotante del panel y del portal).
 *
 * - Las respuestas pueden traer `bloques` (listas, mini-tablas, enlaces
 *   internos) y `sugerencias` de seguimiento; se pintan como texto y
 *   `RouterLink`, nunca con v-html. El texto libre de la respuesta pasa por
 *   `renderizarMarkdownSeguro`, que escapa todo el HTML antes de dar formato.
 * - Chips iniciales: los que mande `/asistente/estado` o, para el personal,
 *   `CHIPS_POR_DEFECTO`.
 * - El aviso de que no reemplaza al químico farmacéutico ni emite
 *   diagnósticos ni recetas queda siempre visible, encima del campo de texto.
 */
import { computed, inject, nextTick, onMounted, onUnmounted, ref } from 'vue'
import { RouterLink, routerKey } from 'vue-router'
import { ArrowRight, Bot, FileSpreadsheet, Paperclip, Send, ShieldAlert, Sparkles, X } from 'lucide-vue-next'
import { CHIPS_POR_DEFECTO, useAsistente, type ChipAsistente } from '@/composables/useAsistente'
import { renderizarMarkdownSeguro } from '@/utils/markdownSeguro'

const props = withDefaults(
  defineProps<{
    rol?: 'cliente' | 'farmaceutico' | 'administrador' | string
  }>(),
  { rol: 'cliente' },
)

const abierto = ref(false)
const entrada = ref('')
const botonDisparadorRef = ref<HTMLButtonElement | null>(null)
const inputRef = ref<HTMLInputElement | null>(null)
const inputArchivoRef = ref<HTMLInputElement | null>(null)
const botonCerrarRef = ref<HTMLButtonElement | null>(null)

const esAdmin = computed(() => props.rol === 'administrador')
const esPersonal = computed(() =>
  props.rol === 'administrador' || props.rol === 'farmaceutico',
)

/* Sin IA configurada (`habilitado: false`), el personal sigue pudiendo
   escribir y usar los chips: el backend responde lo operativo igual. */
const puedeEscribir = computed(() => habilitado.value !== false || esPersonal.value)

const {
  habilitado,
  cargando,
  importando,
  error,
  mensajes,
  previsualizacion,
  nombreArchivoImportacion,
  chips,
  verificarEstado,
  enviar,
  previsualizarImportacion,
  confirmarImportacion,
  cancelarImportacion,
} = useAsistente({ esPersonal: () => esPersonal.value })


const SUGERENCIAS_CLIENTE: ChipAsistente[] = [
  '¿Tienen amoxicilina 500mg disponible?',
  '¿Paracetamol requiere receta médica?',
  '¿Hay interacción entre ibuprofeno y omeprazol?',
].map((texto) => ({ etiqueta: texto, consulta: texto }))

/** Chips iniciales: los contextuales del servidor o, si no manda, los de siempre. */
const chipsIniciales = computed<ChipAsistente[]>(() => {
  if (chips.value.length > 0) return chips.value
  return esPersonal.value ? CHIPS_POR_DEFECTO : SUGERENCIAS_CLIENTE
})

/** Sugerencias de seguimiento: solo las de la última respuesta. */
const sugerenciasSeguimiento = computed<string[]>(() => {
  const ultimo = mensajes.value[mensajes.value.length - 1]
  return ultimo?.role === 'assistant' ? ultimo.sugerencias ?? [] : []
})

/* Sin router (p. ej. un montaje aislado) los enlaces caen a <a href>. */
const hayRouter = Boolean(inject(routerKey, null))

async function abrirPanel() {
  abierto.value = true
  if (habilitado.value === null) {
    await verificarEstado()
  }
  await nextTick()
  if (!puedeEscribir.value) {
    botonCerrarRef.value?.focus()
  } else {
    inputRef.value?.focus()
  }
}

function cerrarPanel() {
  if (!abierto.value) return
  abierto.value = false
  nextTick(() => {
    botonDisparadorRef.value?.focus()
  })
}

async function enviarMensaje(texto?: string) {
  const contenido = (texto ?? entrada.value).trim()
  if (!contenido) return
  if (!texto) entrada.value = ''
  await enviar(contenido)
}

function abrirSelectorArchivo() {
  inputArchivoRef.value?.click()
}

async function alSeleccionarArchivo(evento: Event) {
  const input = evento.target as HTMLInputElement
  const archivo = input.files?.[0]
  input.value = ''
  if (!archivo) return
  await previsualizarImportacion(archivo)
}

function alPulsarTecla(evento: KeyboardEvent) {
  if (evento.key === 'Escape' && abierto.value) {
    cerrarPanel()
  }
}

onMounted(() => {
  document.addEventListener('keydown', alPulsarTecla)
})

onUnmounted(() => {
  document.removeEventListener('keydown', alPulsarTecla)
})
</script>

<template>
  <div class="fixed bottom-4 right-4 z-40">
    <Transition
      enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
      enter-from-class="opacity-0 translate-y-2 scale-95"
      leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
      leave-to-class="opacity-0 translate-y-2 scale-95"
    >
      <section
        v-if="abierto"
        role="dialog"
        aria-modal="false"
        aria-label="Asistente de Botica San Juan"
        class="mb-3 flex max-h-[75vh] w-[calc(100vw-2rem)] flex-col overflow-hidden rounded-2xl border border-borde-sutil bg-superficie-flotante shadow-xl sm:w-96"
      >
        <header class="flex items-center justify-between gap-2 border-b border-borde-sutil bg-botica-700 px-4 py-3 text-white">
          <div class="flex items-center gap-2">
            <Bot class="size-5 shrink-0" aria-hidden="true" />
            <div>
              <h2 class="text-sm font-semibold leading-tight">
                Asistente de Botica
              </h2>
              <p class="text-2xs text-botica-100">
                {{ esPersonal ? 'Modo gestión e inventario' : 'Consultas de catálogo' }}
              </p>
            </div>
          </div>
          <button
            ref="botonCerrarRef"
            type="button"
            class="rounded-lg p-1 text-botica-100 transition-colors hover:bg-botica-800 hover:text-white focus-visible:outline-2 focus-visible:outline-white motion-reduce:transition-none"
            aria-label="Cerrar asistente"
            @click="cerrarPanel"
          >
            <X class="size-4" aria-hidden="true" />
          </button>
        </header>

        <div
          class="min-h-0 flex-1 space-y-3 overflow-y-auto p-4 text-sm"
          aria-live="polite"
        >
          <div
            v-if="!puedeEscribir"
            class="rounded-xl border border-borde-sutil bg-superficie-hundida p-3 text-xs text-texto-secundario"
          >
            El asistente está deshabilitado porque no hay un proveedor de IA configurado en el servidor.
          </div>

          <template v-else>
            <div
              v-if="habilitado === false"
              class="rounded-xl border border-borde-sutil bg-superficie-hundida p-3 text-xs text-texto-secundario"
              data-prueba="aviso-sin-ia"
            >
              El chat libre con IA no está configurado, pero puedes hacer consultas operativas (stock, vencimientos, ventas, caja y SUNAT)<template v-if="esAdmin"> e importar inventario con archivos .xlsx o .csv</template>.
            </div>

            <div v-if="mensajes.length === 0 && puedeEscribir" class="space-y-2">
              <p class="text-xs text-texto-secundario">
                Consulta disponibilidad, vencimientos o ventas según tu perfil.
              </p>
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="chip in chipsIniciales"
                  :key="chip.etiqueta"
                  type="button"
                  class="rounded-lg border border-borde-base bg-superficie-hundida px-2.5 py-1.5 text-left text-xs text-texto-primario transition-colors hover:border-borde-marca disabled:opacity-50 motion-reduce:transition-none"
                  :disabled="cargando || importando"
                  data-prueba="chip-asistente"
                  @click="enviarMensaje(chip.consulta)"
                >
                  {{ chip.etiqueta }}
                </button>
              </div>
            </div>

            <div
              v-for="msg in mensajes"
              :key="msg.id"
              class="flex"
              :class="msg.role === 'user' ? 'justify-end' : 'justify-start'"
            >
              <div
                class="max-w-[85%] rounded-2xl px-3.5 py-2 text-xs leading-relaxed"
                :class="msg.role === 'user'
                  ? 'bg-botica-700 text-white'
                  : 'border border-borde-sutil bg-superficie-hundida text-texto-primario'"
              >
                <span v-if="msg.role === 'user'">{{ msg.content }}</span>
                <template v-else>
                  <!-- El texto libre se escapa por completo antes de dar formato
                       (ver markdownSeguro); los bloques van como texto. -->
                  <!-- eslint-disable-next-line vue/no-v-html -->
                  <div v-if="msg.content" class="space-y-1" v-html="renderizarMarkdownSeguro(msg.content)" />

                  <div
                    v-for="(bloque, i) in msg.bloques ?? []"
                    :key="i"
                    class="mt-2"
                    :data-prueba="`bloque-${bloque.tipo}`"
                  >
                    <template v-if="bloque.tipo === 'lista'">
                      <p v-if="bloque.titulo" class="mb-1 font-semibold text-texto-primario">
                        {{ bloque.titulo }}
                      </p>
                      <ul class="list-disc space-y-0.5 pl-4">
                        <li v-for="(item, j) in bloque.items" :key="j">
                          {{ item }}
                        </li>
                      </ul>
                    </template>

                    <template v-else-if="bloque.tipo === 'tabla'">
                      <div class="-mx-1 overflow-x-auto rounded-lg border border-borde-sutil bg-superficie-elevada">
                        <table class="w-full min-w-max border-collapse text-2xs">
                          <caption
                            v-if="bloque.titulo"
                            class="px-2 pt-1.5 text-left text-xs font-semibold text-texto-primario"
                          >
                            {{ bloque.titulo }}
                          </caption>
                          <thead>
                            <tr class="border-b border-borde-sutil text-texto-terciario">
                              <th
                                v-for="(col, j) in bloque.columnas"
                                :key="j"
                                scope="col"
                                class="whitespace-nowrap px-2 py-1.5 text-left font-medium"
                              >
                                {{ col }}
                              </th>
                            </tr>
                          </thead>
                          <tbody class="divide-y divide-borde-sutil">
                            <tr v-for="(fila, j) in bloque.filas" :key="j">
                              <td
                                v-for="(celda, k) in fila"
                                :key="k"
                                class="px-2 py-1 align-top tabular-nums text-texto-primario"
                              >
                                {{ celda }}
                              </td>
                            </tr>
                          </tbody>
                        </table>
                      </div>
                    </template>

                    <ul v-else-if="bloque.tipo === 'enlaces'" class="flex flex-col gap-1">
                      <li v-for="(enlace, j) in bloque.items" :key="j">
                        <RouterLink
                          v-if="hayRouter"
                          :to="enlace.ruta"
                          class="inline-flex items-center gap-1 font-medium text-texto-marca hover:underline focus-visible:outline-2 focus-visible:outline-anillo-foco"
                          @click="cerrarPanel"
                        >
                          <ArrowRight class="size-3" aria-hidden="true" />
                          {{ enlace.texto }}
                        </RouterLink>
                        <a
                          v-else
                          :href="enlace.ruta"
                          class="inline-flex items-center gap-1 font-medium text-texto-marca hover:underline"
                        >
                          <ArrowRight class="size-3" aria-hidden="true" />
                          {{ enlace.texto }}
                        </a>
                      </li>
                    </ul>
                  </div>
                </template>
              </div>
            </div>

            <div
              v-if="sugerenciasSeguimiento.length > 0 && !cargando"
              class="flex flex-wrap gap-1.5"
              aria-label="Sugerencias para seguir"
              role="group"
            >
              <button
                v-for="sug in sugerenciasSeguimiento"
                :key="sug"
                type="button"
                class="rounded-full border border-borde-marca/50 bg-superficie-elevada px-2.5 py-1 text-left text-2xs font-medium text-texto-marca transition-colors hover:bg-superficie-interactiva disabled:opacity-50 motion-reduce:transition-none"
                :disabled="importando"
                data-prueba="sugerencia-asistente"
                @click="enviarMensaje(sug)"
              >
                {{ sug }}
              </button>
            </div>

            <div
              v-if="previsualizacion && esAdmin"
              class="space-y-2.5 rounded-xl border border-borde-marca bg-superficie-elevada p-3 text-xs"
              aria-label="Previsualización de importación"
            >
              <div class="flex items-center gap-2 font-semibold text-texto-primario">
                <FileSpreadsheet class="size-4 shrink-0 text-botica-700" aria-hidden="true" />
                <span class="truncate">{{ nombreArchivoImportacion ?? 'Archivo cargado' }}</span>
              </div>

              <dl class="grid grid-cols-2 gap-1.5 rounded-lg bg-superficie-hundida p-2 text-2xs">
                <div>
                  <dt class="text-texto-terciario">Válidas</dt>
                  <dd class="font-semibold text-texto-primario">{{ previsualizacion.resumen.validas }}</dd>
                </div>
                <div>
                  <dt class="text-texto-terciario">Duplicados</dt>
                  <dd class="font-semibold text-texto-primario">{{ previsualizacion.resumen.duplicados }}</dd>
                </div>
                <div>
                  <dt class="text-texto-terciario">Advertencias</dt>
                  <dd class="font-semibold text-texto-primario">{{ previsualizacion.resumen.advertencias }}</dd>
                </div>
                <div>
                  <dt class="text-texto-terciario">Errores</dt>
                  <dd class="font-semibold text-peligro-700 dark:text-peligro-400">{{ previsualizacion.resumen.con_errores }}</dd>
                </div>
              </dl>

              <ul
                v-if="previsualizacion.errores.length > 0"
                class="space-y-1 rounded-lg bg-peligro-50 p-2 text-2xs text-peligro-700 dark:bg-peligro-500/15 dark:text-peligro-400"
              >
                <li v-for="(err, idx) in previsualizacion.errores.slice(0, 3)" :key="idx">
                  Fila {{ err.fila }}: {{ err.mensaje }}
                </li>
              </ul>

              <div class="flex items-center gap-2 pt-1">
                <button
                  type="button"
                  :disabled="!previsualizacion.token_confirmacion || importando"
                  class="flex-1 rounded-lg bg-botica-700 px-3 py-1.5 text-xs font-semibold text-white transition-colors hover:bg-botica-800 focus-visible:outline-2 focus-visible:outline-anillo-foco disabled:opacity-50 motion-reduce:transition-none"
                  @click="confirmarImportacion"
                >
                  {{ importando ? 'Importando…' : 'Confirmar importación' }}
                </button>
                <button
                  type="button"
                  :disabled="importando"
                  class="rounded-lg border border-borde-base bg-superficie-hundida px-3 py-1.5 text-xs font-medium text-texto-primario transition-colors hover:border-borde-marca focus-visible:outline-2 focus-visible:outline-anillo-foco disabled:opacity-50 motion-reduce:transition-none"
                  @click="cancelarImportacion"
                >
                  Cancelar
                </button>
              </div>
            </div>

            <p v-if="cargando || importando" class="text-xs text-texto-terciario">
              {{ importando ? 'Procesando archivo de inventario…' : 'Consultando información…' }}
            </p>

            <p
              v-if="error"
              role="alert"
              class="rounded-lg bg-peligro-50 px-3 py-2 text-xs text-peligro-700 dark:bg-peligro-500/15 dark:text-peligro-400"
            >
              {{ error }}
            </p>
          </template>
        </div>

        <p
          class="flex items-start gap-1.5 border-t border-borde-sutil bg-superficie-hundida px-3 py-1.5 text-2xs leading-snug text-texto-terciario"
          data-prueba="aviso-asistente"
        >
          <ShieldAlert class="mt-px size-3 shrink-0" aria-hidden="true" />
          No reemplaza la orientación del químico farmacéutico ni emite diagnósticos ni recetas.
        </p>

        <form
          class="flex items-center gap-2 border-t border-borde-sutil bg-superficie-elevada p-3"
          @submit.prevent="enviarMensaje()"
        >
          <template v-if="esAdmin">
            <input
              ref="inputArchivoRef"
              type="file"
              accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
              class="sr-only"
              aria-label="Seleccionar archivo Excel o CSV"
              @change="alSeleccionarArchivo"
            />
            <button
              type="button"
              :disabled="cargando || importando"
              aria-label="Adjuntar archivo Excel o CSV"
              class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg border border-borde-base bg-superficie-hundida text-texto-primario transition-colors hover:border-borde-marca focus-visible:outline-2 focus-visible:outline-anillo-foco disabled:opacity-50 motion-reduce:transition-none"
              @click="abrirSelectorArchivo"
            >
              <Paperclip class="size-4" aria-hidden="true" />
            </button>
          </template>

          <input
            ref="inputRef"
            v-model="entrada"
            type="text"
            maxlength="1000"
            :disabled="!puedeEscribir || cargando || importando"
            placeholder="Escribe tu consulta..."
            aria-label="Mensaje para el asistente"
            class="h-9 min-w-0 flex-1 rounded-lg border border-borde-base bg-superficie-hundida px-3 text-xs text-texto-primario outline-none focus:border-borde-marca disabled:opacity-50"
          />
          <button
            type="submit"
            :disabled="!puedeEscribir || cargando || importando || entrada.trim().length < 2"
            aria-label="Enviar mensaje"
            class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg bg-botica-700 text-white transition-colors hover:bg-botica-800 focus-visible:outline-2 focus-visible:outline-anillo-foco disabled:opacity-50 motion-reduce:transition-none"
          >
            <Send class="size-4" aria-hidden="true" />
          </button>
        </form>
      </section>
    </Transition>

    <button
      ref="botonDisparadorRef"
      type="button"
      class="inline-flex items-center gap-2 rounded-full bg-botica-700 px-4 py-3 text-sm font-semibold text-white shadow-lg transition-transform hover:bg-botica-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco motion-reduce:transition-none"
      :aria-expanded="abierto"
      aria-label="Abrir asistente de botica"
      @click="abierto ? cerrarPanel() : abrirPanel()"
    >
      <Sparkles class="size-4" aria-hidden="true" />
      <span>Asistente</span>
    </button>
  </div>
</template>
