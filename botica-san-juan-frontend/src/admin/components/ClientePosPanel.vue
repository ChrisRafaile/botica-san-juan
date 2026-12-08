<script setup lang="ts">
/**
 * ClientePosPanel · Cliente de la venta con consulta RENIEC / SUNAT
 * ---------------------------------------------------------------------------
 * Al completar 8 dígitos (DNI) u 11 (RUC) consulta sola y rellena nombre o
 * razón social y, con RUC, la dirección. "Guardar y asignar" lo deja en
 * Clientes y en la venta en un solo paso. Escribir un nombre busca entre los
 * clientes ya guardados.
 *
 * Si la consulta no está disponible (sin token, sin red) lo dice y deja
 * digitar todo a mano: nunca bloquea la venta.
 */
import { computed, ref, watch } from 'vue'
import { Search, Loader, Save, UserCheck } from 'lucide-vue-next'
import {
  buscarClientes, consultarDocumento, guardarCliente, mensajeConsulta, rucValido, tipoConsultable,
  type ClienteMostrador,
} from '../services/clientes'

interface ClienteVenta {
  nombre: string
  documento: string
  tipo_documento: 'dni' | 'ruc' | 'ce' | 'sin_documento'
}

const props = withDefaults(defineProps<{ modelValue: ClienteVenta; compacto?: boolean }>(), { compacto: false })
const emit = defineEmits<{ 'update:modelValue': [ClienteVenta] }>()

const direccion = ref({ direccion: '', distrito: '', provincia: '', departamento: '', ubigeo: '' })
const consultando = ref(false)
const guardando = ref(false)
const aviso = ref<{ tono: 'ok' | 'error' | 'info'; texto: string } | null>(null)
const sugerencias = ref<ClienteMostrador[]>([])
let ultimoConsultado = ''
let temporizadorNombre: number | undefined

const cliente = computed(() => props.modelValue)

function actualizar(cambio: Partial<ClienteVenta>) {
  emit('update:modelValue', { ...props.modelValue, ...cambio })
}

const numeroLimpio = computed(() => cliente.value.documento.replace(/\D/g, ''))
const puedeConsultar = computed(() => {
  const tipo = tipoConsultable(numeroLimpio.value)
  if (!tipo) return false
  if (tipo === 'ruc' && !rucValido(numeroLimpio.value)) return false
  return cliente.value.tipo_documento === tipo || cliente.value.tipo_documento === 'sin_documento'
})
const puedeGuardar = computed(() =>
  cliente.value.tipo_documento !== 'sin_documento' && numeroLimpio.value.length >= 8 && cliente.value.nombre.trim() !== '',
)

async function consultar(): Promise<void> {
  const tipo = tipoConsultable(numeroLimpio.value)
  if (!tipo || consultando.value) return
  if (tipo === 'ruc' && !rucValido(numeroLimpio.value)) {
    aviso.value = { tono: 'error', texto: 'El RUC no es válido: revisa los 11 dígitos.' }
    return
  }

  consultando.value = true
  ultimoConsultado = numeroLimpio.value
  aviso.value = null
  try {
    const r = await consultarDocumento(tipo, numeroLimpio.value)
    actualizar({ tipo_documento: tipo, documento: r.numero_documento, nombre: r.nombre })
    direccion.value = {
      direccion: r.direccion ?? '',
      distrito: r.distrito ?? '',
      provincia: r.provincia ?? '',
      departamento: r.departamento ?? '',
      ubigeo: r.ubigeo ?? '',
    }
    const fuente = r.fuente === 'clientes' ? 'Cliente ya registrado' : r.fuente === 'reniec' ? 'Datos de RENIEC' : 'Datos de SUNAT'
    const estado = r.estado_sunat && r.estado_sunat !== 'ACTIVO' ? ` · ${r.estado_sunat}` : ''
    aviso.value = { tono: 'ok', texto: `${fuente}${estado}` }
  } catch (error: unknown) {
    aviso.value = { tono: 'error', texto: mensajeConsulta(error) }
  } finally {
    consultando.value = false
  }
}

/* Consulta sola al completar los dígitos, una vez por número. */
watch(numeroLimpio, (numero) => {
  if (puedeConsultar.value && numero !== ultimoConsultado) void consultar()
})

async function guardarYAsignar(): Promise<void> {
  if (!puedeGuardar.value || guardando.value) return
  guardando.value = true
  try {
    const guardado = await guardarCliente({
      tipo_documento: cliente.value.tipo_documento as 'dni' | 'ruc' | 'ce',
      numero_documento: numeroLimpio.value,
      nombre: cliente.value.nombre.trim(),
      direccion: direccion.value.direccion || null,
      distrito: direccion.value.distrito || null,
      provincia: direccion.value.provincia || null,
      departamento: direccion.value.departamento || null,
      ubigeo: direccion.value.ubigeo || null,
    })
    actualizar({ nombre: guardado.nombre, documento: guardado.numero_documento, tipo_documento: guardado.tipo_documento })
    aviso.value = { tono: 'ok', texto: 'Cliente guardado y asignado a la venta.' }
  } catch (error: unknown) {
    aviso.value = { tono: 'error', texto: mensajeConsulta(error) }
  } finally {
    guardando.value = false
  }
}

function alEscribirNombre(valor: string) {
  actualizar({ nombre: valor })
  if (temporizadorNombre) window.clearTimeout(temporizadorNombre)
  if (valor.trim().length < 3 || props.compacto) {
    sugerencias.value = []
    return
  }
  temporizadorNombre = window.setTimeout(async () => {
    try {
      sugerencias.value = (await buscarClientes(valor.trim(), 1, 6)).data
    } catch {
      sugerencias.value = []
    }
  }, 300)
}

function cerrarSugerencias() {
  window.setTimeout(() => { sugerencias.value = [] }, 200)
}

function elegir(c: ClienteMostrador) {
  ultimoConsultado = c.numero_documento
  actualizar({ nombre: c.nombre, documento: c.numero_documento, tipo_documento: c.tipo_documento })
  direccion.value = {
    direccion: c.direccion ?? '', distrito: c.distrito ?? '', provincia: c.provincia ?? '',
    departamento: c.departamento ?? '', ubigeo: c.ubigeo ?? '',
  }
  sugerencias.value = []
  aviso.value = { tono: 'ok', texto: 'Cliente ya registrado' }
}

const claseCampo = 'h-9 rounded-lg border border-borde-base bg-superficie-hundida px-2.5 text-sm text-texto-primario outline-none focus:border-borde-marca'
</script>

<template>
  <div class="space-y-2">
    <div class="flex gap-2">
      <select
        :value="cliente.tipo_documento"
        aria-label="Tipo de documento"
        :class="[claseCampo, 'w-24 px-2']"
        @change="actualizar({ tipo_documento: ($event.target as HTMLSelectElement).value as ClienteVenta['tipo_documento'] })"
      >
        <option value="sin_documento">
          Ninguno
        </option>
        <option value="dni">
          DNI
        </option>
        <option value="ruc">
          RUC
        </option>
        <option value="ce">
          C.E.
        </option>
      </select>
      <input
        :value="cliente.documento"
        type="text"
        inputmode="numeric"
        maxlength="15"
        placeholder="DNI (8) o RUC (11)"
        aria-label="Número de documento"
        data-prueba="cliente-documento"
        :class="[claseCampo, 'min-w-0 flex-1']"
        @input="actualizar({ documento: ($event.target as HTMLInputElement).value })"
        @keydown.enter.prevent.stop="consultar()"
      />
      <button
        type="button"
        class="inline-flex h-9 shrink-0 items-center gap-1 rounded-lg border border-borde-base px-2 text-xs font-medium text-texto-secundario hover:border-borde-marca disabled:opacity-50"
        :disabled="!tipoConsultable(numeroLimpio) || consultando"
        title="Consultar RENIEC / SUNAT"
        aria-label="Consultar RENIEC / SUNAT"
        data-prueba="cliente-consultar"
        @click="consultar()"
      >
        <Loader
          v-if="consultando"
          class="size-4 animate-spin"
          aria-hidden="true"
        />
        <Search
          v-else
          class="size-4"
          aria-hidden="true"
        />
        <span v-if="!compacto">RENIEC / SUNAT</span>
      </button>
    </div>

    <div class="relative">
      <input
        :value="cliente.nombre"
        type="text"
        maxlength="255"
        placeholder="Nombres y apellidos / Razón social"
        aria-label="Nombre o razón social del cliente"
        data-prueba="cliente-nombre"
        :class="[claseCampo, 'w-full']"
        @input="alEscribirNombre(($event.target as HTMLInputElement).value)"
        @blur="cerrarSugerencias()"
      />
      <ul
        v-if="sugerencias.length"
        class="absolute z-20 mt-1 max-h-48 w-full overflow-y-auto rounded-lg border border-borde-sutil bg-superficie-elevada shadow-[var(--elev-2)]"
      >
        <li
          v-for="c in sugerencias"
          :key="c.id"
        >
          <button
            type="button"
            class="w-full px-3 py-1.5 text-left text-sm hover:bg-superficie-interactiva"
            @mousedown.prevent="elegir(c)"
          >
            {{ c.nombre }}
            <span class="text-xs text-texto-terciario">· {{ c.tipo_documento.toUpperCase() }} {{ c.numero_documento }}</span>
          </button>
        </li>
      </ul>
    </div>

    <template v-if="!compacto && (cliente.tipo_documento === 'ruc' || direccion.direccion)">
      <input
        v-model="direccion.direccion"
        type="text"
        placeholder="Dirección"
        aria-label="Dirección"
        data-prueba="cliente-direccion"
        :class="[claseCampo, 'w-full']"
      />
      <div class="grid grid-cols-3 gap-1.5">
        <input
          v-model="direccion.distrito"
          type="text"
          placeholder="Distrito"
          aria-label="Distrito"
          :class="[claseCampo, 'min-w-0 px-2 text-xs']"
        />
        <input
          v-model="direccion.provincia"
          type="text"
          placeholder="Provincia"
          aria-label="Provincia"
          :class="[claseCampo, 'min-w-0 px-2 text-xs']"
        />
        <input
          v-model="direccion.departamento"
          type="text"
          placeholder="Departamento"
          aria-label="Departamento"
          :class="[claseCampo, 'min-w-0 px-2 text-xs']"
        />
      </div>
    </template>

    <div class="flex items-center justify-between gap-2">
      <p
        v-if="aviso"
        class="flex items-center gap-1 text-xs"
        :class="aviso.tono === 'error' ? 'text-peligro-700 dark:text-peligro-500' : 'text-texto-secundario'"
        role="status"
        data-prueba="cliente-aviso"
      >
        <UserCheck
          v-if="aviso.tono === 'ok'"
          class="size-3.5 text-exito-600"
          aria-hidden="true"
        />
        {{ aviso.texto }}
      </p>
      <span v-else />
      <button
        v-if="!compacto"
        type="button"
        class="inline-flex h-8 shrink-0 items-center gap-1 rounded-lg bg-botica-600 px-2.5 text-xs font-medium text-white hover:bg-botica-700 disabled:opacity-50"
        :disabled="!puedeGuardar || guardando"
        data-prueba="cliente-guardar"
        @click="guardarYAsignar()"
      >
        <Save
          class="size-3.5"
          aria-hidden="true"
        />
        Guardar y asignar
      </button>
    </div>
  </div>
</template>
