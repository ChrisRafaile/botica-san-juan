<script setup lang="ts">
/**
 * GraficoDistribucionInventario · Reparto de productos por estado
 * ---------------------------------------------------------------------------
 * Vuelve al reporte de inventario la dona que se perdió al separarlo del de
 * ventas (commit 38dbd2f). Antes repartía «crítico / bajo / normal» calculado
 * en el navegador sobre 200 productos; ahora usa los contadores del servidor,
 * que cruzan stock con lotes y cubren la búsqueda entera, igual que los chips.
 * Así la dona y los chips nunca pueden contradecirse.
 *
 * Cada fila de la leyenda es un botón que aplica el filtro de ese estado.
 */
import { computed, ref } from 'vue'

type Estado = 'vencido' | 'por_vencer' | 'agotado' | 'vigente'

const props = defineProps<{
  conteos: Partial<Record<'todos' | Estado, number>> | undefined
  activo?: string
}>()

const emit = defineEmits<{ filtrar: [estado: Estado] }>()

/* Orden de gravedad, el mismo que los chips. */
const SEGMENTOS: Array<{ clave: Estado; etiqueta: string; color: string; fondo: string; texto: string }> = [
  { clave: 'vencido', etiqueta: 'Vencido', color: 'var(--color-peligro-600)', fondo: 'bg-peligro-50 dark:bg-peligro-600/10', texto: 'text-peligro-700 dark:text-peligro-500' },
  { clave: 'por_vencer', etiqueta: 'Por vencer', color: 'var(--color-alerta-600)', fondo: 'bg-alerta-50 dark:bg-alerta-600/10', texto: 'text-alerta-700 dark:text-alerta-500' },
  { clave: 'agotado', etiqueta: 'Agotado', color: 'var(--color-neutro-400)', fondo: 'bg-superficie-hundida', texto: 'text-texto-secundario' },
  { clave: 'vigente', etiqueta: 'Vigente', color: 'var(--color-exito-600)', fondo: 'bg-exito-50 dark:bg-exito-600/10', texto: 'text-exito-700 dark:text-exito-500' },
]

const resaltado = ref<Estado | null>(null)

const total = computed(() =>
  SEGMENTOS.reduce((suma, s) => suma + (props.conteos?.[s.clave] ?? 0), 0),
)

const tramos = computed(() => {
  let acumulado = 0
  return SEGMENTOS.map((s) => {
    const valor = props.conteos?.[s.clave] ?? 0
    const porcentaje = total.value > 0 ? (valor / total.value) * 100 : 0
    const tramo = { ...s, valor, porcentaje, desde: acumulado, hasta: acumulado + porcentaje }
    acumulado += porcentaje
    return tramo
  })
})

const fondoDona = computed(() => {
  if (total.value === 0) return { background: 'var(--color-neutro-200)' }
  const partes = tramos.value
    .filter(t => t.porcentaje > 0)
    .map(t => `${t.color} ${t.desde.toFixed(2)}% ${t.hasta.toFixed(2)}%`)
  return { background: `conic-gradient(${partes.join(', ')})` }
})

/** Productos con algún problema: vencidos, por vencer o agotados. */
const riesgo = computed(() => {
  if (total.value === 0) return '0%'
  const vigentes = props.conteos?.vigente ?? 0
  return `${Math.round(((total.value - vigentes) / total.value) * 100)}%`
})

const tramoResaltado = computed(() => tramos.value.find(t => t.clave === resaltado.value) ?? null)

/* Qué tramo hay bajo el puntero: ángulo desde las 12 en sentido horario,
   sólo dentro del anillo (no en el hueco ni fuera). */
const alMoverSobreDona = (evento: MouseEvent) => {
  const caja = (evento.currentTarget as HTMLElement).getBoundingClientRect()
  const dx = evento.clientX - caja.left - caja.width / 2
  const dy = evento.clientY - caja.top - caja.height / 2
  const radio = Math.hypot(dx, dy)
  const exterior = caja.width / 2

  if (radio > exterior || radio < exterior - 20) {
    resaltado.value = null
    return
  }

  const angulo = ((Math.atan2(dy, dx) * 180) / Math.PI + 90 + 360) % 360
  const porcentaje = (angulo / 360) * 100
  resaltado.value = tramos.value.find(t => t.porcentaje > 0 && porcentaje <= t.hasta)?.clave ?? null
}
</script>

<template>
  <section
    class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80"
    data-test="grafico-distribucion"
  >
    <div class="flex items-start justify-between gap-4">
      <div>
        <h2 class="text-xl font-bold text-texto-primario">
          Distribución de stock
        </h2>
        <p class="text-sm text-texto-terciario">
          Productos por estado, sobre la búsqueda actual.
        </p>
      </div>
      <span class="rounded-full bg-superficie-interactiva px-3 py-1 text-xs font-semibold text-texto-secundario">
        {{ total }} productos
      </span>
    </div>

    <div class="mt-6 flex flex-col items-center gap-5 md:flex-row md:justify-between">
      <div
        class="relative size-44 shrink-0 rounded-full transition-transform duration-300"
        :class="resaltado ? 'scale-[1.02]' : ''"
        :style="fondoDona"
        role="img"
        :aria-label="`Distribución: ${tramos.map(t => `${t.etiqueta} ${t.valor}`).join(', ')}`"
        @mousemove="alMoverSobreDona"
        @mouseleave="resaltado = null"
      >
        <div class="absolute inset-5 rounded-full bg-superficie-elevada" />
        <div class="absolute inset-0 flex items-center justify-center text-center">
          <div v-if="tramoResaltado">
            <p class="text-xs font-semibold uppercase tracking-wide text-texto-terciario">
              {{ tramoResaltado.etiqueta }}
            </p>
            <p class="text-2xl font-bold text-texto-primario">
              {{ Math.round(tramoResaltado.porcentaje) }}%
            </p>
          </div>
          <div v-else>
            <p class="text-xs font-semibold uppercase tracking-wide text-texto-terciario">
              Riesgo
            </p>
            <p
              class="text-2xl font-bold text-texto-primario"
              data-test="riesgo"
            >
              {{ riesgo }}
            </p>
          </div>
        </div>
      </div>

      <div class="w-full space-y-2 md:max-w-xs">
        <button
          v-for="t in tramos"
          :key="t.clave"
          type="button"
          class="flex w-full items-center justify-between rounded-xl px-4 py-2.5 transition-all duration-200 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-anillo-foco"
          :class="[t.fondo, resaltado === t.clave || activo === t.clave ? 'ring-2 ring-borde-marca' : '']"
          :data-test="`leyenda-${t.clave}`"
          @mouseenter="resaltado = t.clave"
          @mouseleave="resaltado = null"
          @click="emit('filtrar', t.clave)"
        >
          <span class="flex items-center gap-2 text-sm font-medium" :class="t.texto">
            <span
              class="size-2.5 rounded-full"
              :style="{ background: t.color }"
              aria-hidden="true"
            />
            {{ t.etiqueta }}
          </span>
          <span class="text-lg font-bold tabular-nums" :class="t.texto">{{ t.valor }}</span>
        </button>
      </div>
    </div>
  </section>
</template>
