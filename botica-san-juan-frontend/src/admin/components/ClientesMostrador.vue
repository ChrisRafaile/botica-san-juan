<script setup lang="ts">
/**
 * ClientesMostrador · Clientes → Clientes de mostrador
 * ---------------------------------------------------------------------------
 * Los clientes de la boleta / factura (DNI, RUC, C.E.), distintos de las
 * cuentas de la tienda web. "Nuevo cliente" consulta RENIEC (DNI) o SUNAT
 * (RUC) al completar los dígitos y rellena nombre o razón social y dirección.
 */
import { onMounted, ref, watch } from 'vue'
import { Loader, Pencil, Plus, Search, Trash2, X } from 'lucide-vue-next'
import { useAdminToast } from '../composables/useAdminToast'
import {
  actualizarCliente, buscarClientes, consultarDocumento, eliminarCliente, guardarCliente,
  mensajeConsulta, rucValido, tipoConsultable,
  type ClienteMostrador, type TipoDocumentoCliente,
} from '../services/clientes'

const { notifyError, notifySuccess } = useAdminToast()

const q = ref('')
const pagina = ref(1)
const ultimaPagina = ref(1)
const total = ref(0)
const clientes = ref<ClienteMostrador[]>([])
const cargando = ref(false)
let rebote: ReturnType<typeof setTimeout> | undefined

async function cargar(): Promise<void> {
  cargando.value = true
  try {
    const r = await buscarClientes(q.value.trim(), pagina.value, 15)
    clientes.value = r.data
    ultimaPagina.value = r.last_page
    total.value = r.total
  } catch (error) {
    notifyError('Clientes', mensajeConsulta(error))
  } finally {
    cargando.value = false
  }
}

watch(q, () => {
  clearTimeout(rebote)
  rebote = setTimeout(() => { pagina.value = 1; void cargar() }, 300)
})

/* --------------------------------------------------------- formulario */

const vacio = (): ClienteMostrador => ({
  tipo_documento: 'dni', numero_documento: '', nombre: '', direccion: '', distrito: '',
  provincia: '', departamento: '', ubigeo: '', telefono: '', correo: '',
})
const abierto = ref(false)
const form = ref<ClienteMostrador>(vacio())
const consultando = ref(false)
const guardando = ref(false)
const aviso = ref<{ error: boolean; texto: string } | null>(null)
let ultimoConsultado = ''

function nuevo(): void {
  form.value = vacio()
  aviso.value = null
  ultimoConsultado = ''
  abierto.value = true
}

function editar(c: ClienteMostrador): void {
  form.value = { ...vacio(), ...c }
  aviso.value = null
  ultimoConsultado = c.numero_documento
  abierto.value = true
}

async function consultar(): Promise<void> {
  const numero = form.value.numero_documento.replace(/\D/g, '')
  const tipo = tipoConsultable(numero)
  if (!tipo || consultando.value) return
  if (tipo === 'ruc' && !rucValido(numero)) {
    aviso.value = { error: true, texto: 'El RUC no es válido: revisa los 11 dígitos.' }
    return
  }
  consultando.value = true
  ultimoConsultado = numero
  aviso.value = null
  try {
    const r = await consultarDocumento(tipo, numero)
    form.value = {
      ...form.value,
      id: form.value.id ?? r.cliente_id ?? undefined,
      tipo_documento: tipo,
      numero_documento: r.numero_documento,
      nombre: r.nombre,
      direccion: r.direccion ?? form.value.direccion,
      distrito: r.distrito ?? form.value.distrito,
      provincia: r.provincia ?? form.value.provincia,
      departamento: r.departamento ?? form.value.departamento,
      ubigeo: r.ubigeo ?? form.value.ubigeo,
      estado_sunat: r.estado_sunat ?? null,
      condicion_sunat: r.condicion_sunat ?? null,
    }
    const fuente = r.fuente === 'clientes' ? 'Ya estaba registrado' : r.fuente === 'reniec' ? 'Datos de RENIEC' : 'Datos de SUNAT'
    const estado = r.estado_sunat ? ` · ${r.estado_sunat}${r.condicion_sunat ? ` / ${r.condicion_sunat}` : ''}` : ''
    aviso.value = { error: false, texto: `${fuente}${estado}` }
  } catch (error) {
    aviso.value = { error: true, texto: mensajeConsulta(error) }
  } finally {
    consultando.value = false
  }
}

watch(() => form.value.numero_documento, (valor) => {
  const numero = (valor ?? '').replace(/\D/g, '')
  const tipo = tipoConsultable(numero)
  if (!abierto.value || !tipo || numero === ultimoConsultado) return
  if (form.value.tipo_documento !== tipo && form.value.tipo_documento !== 'ce') form.value.tipo_documento = tipo
  if (form.value.tipo_documento === tipo && (tipo === 'dni' || rucValido(numero))) void consultar()
})

async function guardar(): Promise<void> {
  if (!form.value.numero_documento.trim() || !form.value.nombre.trim()) {
    aviso.value = { error: true, texto: 'Faltan el documento y el nombre.' }
    return
  }
  guardando.value = true
  const datos: ClienteMostrador = {
    ...form.value,
    numero_documento: form.value.numero_documento.replace(/\D/g, ''),
    nombre: form.value.nombre.trim(),
    correo: form.value.correo?.trim() || null,
  }
  try {
    if (form.value.id) await actualizarCliente(form.value.id, datos)
    else await guardarCliente(datos)
    notifySuccess('Cliente guardado', datos.nombre)
    abierto.value = false
    await cargar()
  } catch (error) {
    aviso.value = { error: true, texto: mensajeConsulta(error) }
  } finally {
    guardando.value = false
  }
}

async function borrar(c: ClienteMostrador): Promise<void> {
  if (!c.id || !window.confirm(`¿Eliminar a ${c.nombre}? Sus ventas anteriores no cambian.`)) return
  try {
    await eliminarCliente(c.id)
    notifySuccess('Cliente eliminado', c.nombre)
    await cargar()
  } catch (error) {
    notifyError('Clientes', mensajeConsulta(error))
  }
}

const etiquetaTipo: Record<TipoDocumentoCliente, string> = { dni: 'DNI', ruc: 'RUC', ce: 'C.E.' }
const campo = 'h-10 w-full rounded-lg border border-borde-base px-3 text-sm'

onMounted(cargar)
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
      <div class="relative flex-1">
        <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-texto-terciario" />
        <input
          v-model="q"
          type="search"
          placeholder="Buscar por nombre, DNI o RUC"
          aria-label="Buscar cliente"
          data-prueba="buscar-cliente-mostrador"
          :class="[campo, 'pl-9']"
        />
      </div>
      <button
        type="button"
        data-prueba="nuevo-cliente-mostrador"
        class="inline-flex items-center justify-center gap-2 rounded-xl bg-botica-700 px-4 py-2.5 text-white hover:bg-botica-800"
        @click="nuevo()"
      >
        <Plus class="size-4" />
        Nuevo cliente
      </button>
    </div>

    <div class="overflow-x-auto rounded-2xl bg-superficie-elevada shadow ring-1 ring-borde-sutil/80">
      <table class="w-full text-sm">
        <thead class="text-left text-xs uppercase text-texto-terciario">
          <tr>
            <th class="px-4 py-3">
              Documento
            </th>
            <th class="px-4 py-3">
              Nombre / razón social
            </th>
            <th class="px-4 py-3">
              Dirección
            </th>
            <th class="px-4 py-3" />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="c in clientes"
            :key="c.id"
            class="border-t border-borde-sutil"
          >
            <td class="whitespace-nowrap px-4 py-2.5 font-mono">
              {{ etiquetaTipo[c.tipo_documento] }} {{ c.numero_documento }}
            </td>
            <td class="px-4 py-2.5 font-medium">
              {{ c.nombre }}
            </td>
            <td class="px-4 py-2.5 text-texto-secundario">
              {{ [c.direccion, c.distrito, c.provincia, c.departamento].filter(Boolean).join(' · ') || '—' }}
            </td>
            <td class="whitespace-nowrap px-4 py-2.5 text-right">
              <button
                type="button"
                class="rounded p-1.5 hover:bg-superficie-interactiva"
                :aria-label="`Editar ${c.nombre}`"
                @click="editar(c)"
              >
                <Pencil class="size-4" />
              </button>
              <button
                type="button"
                class="rounded p-1.5 text-peligro-600 hover:bg-peligro-50"
                :aria-label="`Eliminar ${c.nombre}`"
                @click="borrar(c)"
              >
                <Trash2 class="size-4" />
              </button>
            </td>
          </tr>
          <tr v-if="!clientes.length">
            <td
              colspan="4"
              class="px-4 py-8 text-center text-texto-secundario"
            >
              {{ cargando ? 'Cargando…' : 'Aún no hay clientes de mostrador. Se guardan desde el Punto de venta o con «Nuevo cliente».' }}
            </td>
          </tr>
        </tbody>
      </table>
      <div
        v-if="ultimaPagina > 1"
        class="flex items-center justify-between border-t border-borde-sutil px-4 py-2 text-sm"
      >
        <span>{{ total }} cliente(s)</span>
        <div class="flex gap-2">
          <button
            type="button"
            class="rounded border border-borde-base px-3 py-1 disabled:opacity-50"
            :disabled="pagina <= 1"
            @click="pagina--; cargar()"
          >
            Anterior
          </button>
          <span>{{ pagina }} / {{ ultimaPagina }}</span>
          <button
            type="button"
            class="rounded border border-borde-base px-3 py-1 disabled:opacity-50"
            :disabled="pagina >= ultimaPagina"
            @click="pagina++; cargar()"
          >
            Siguiente
          </button>
        </div>
      </div>
    </div>

    <div
      v-if="abierto"
      class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-neutro-950/60 p-4"
    >
      <form
        class="my-8 w-full max-w-xl space-y-3 rounded-2xl bg-superficie-elevada p-6 shadow-2xl"
        role="dialog"
        aria-modal="true"
        aria-label="Cliente de mostrador"
        data-prueba="form-cliente-mostrador"
        @submit.prevent="guardar()"
      >
        <div class="flex items-center justify-between">
          <h2 class="text-lg font-semibold">
            {{ form.id ? 'Editar cliente' : 'Nuevo cliente' }}
          </h2>
          <button
            type="button"
            class="rounded p-1.5 hover:bg-superficie-interactiva"
            aria-label="Cerrar"
            @click="abierto = false"
          >
            <X class="size-5" />
          </button>
        </div>

        <div class="grid grid-cols-[7rem_1fr_auto] gap-2">
          <select
            v-model="form.tipo_documento"
            aria-label="Tipo de documento"
            :class="campo"
          >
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
            v-model="form.numero_documento"
            inputmode="numeric"
            maxlength="15"
            required
            placeholder="DNI (8) o RUC (11)"
            aria-label="Número de documento"
            data-prueba="cliente-mostrador-documento"
            :class="campo"
          />
          <button
            type="button"
            class="inline-flex h-10 items-center gap-1 rounded-lg border border-borde-base px-3 text-sm disabled:opacity-50"
            :disabled="!tipoConsultable(form.numero_documento) || consultando"
            data-prueba="cliente-mostrador-consultar"
            @click="consultar()"
          >
            <Loader
              v-if="consultando"
              class="size-4 animate-spin"
            />
            <Search
              v-else
              class="size-4"
            />
            Consultar RENIEC / SUNAT
          </button>
        </div>
        <p
          v-if="aviso"
          role="status"
          data-prueba="cliente-mostrador-aviso"
          class="text-sm"
          :class="aviso.error ? 'text-peligro-700' : 'text-texto-secundario'"
        >
          {{ aviso.texto }}
        </p>

        <input
          v-model="form.nombre"
          required
          maxlength="255"
          placeholder="Nombres y apellidos / Razón social"
          aria-label="Nombre o razón social"
          data-prueba="cliente-mostrador-nombre"
          :class="campo"
        />
        <input
          v-model="form.direccion"
          maxlength="255"
          placeholder="Dirección"
          aria-label="Dirección"
          data-prueba="cliente-mostrador-direccion"
          :class="campo"
        />
        <div class="grid grid-cols-3 gap-2">
          <input
            v-model="form.distrito"
            maxlength="100"
            placeholder="Distrito"
            aria-label="Distrito"
            :class="campo"
          />
          <input
            v-model="form.provincia"
            maxlength="100"
            placeholder="Provincia"
            aria-label="Provincia"
            :class="campo"
          />
          <input
            v-model="form.departamento"
            maxlength="100"
            placeholder="Departamento"
            aria-label="Departamento"
            :class="campo"
          />
        </div>
        <div class="grid grid-cols-2 gap-2">
          <input
            v-model="form.telefono"
            maxlength="30"
            placeholder="Teléfono"
            aria-label="Teléfono"
            :class="campo"
          />
          <input
            v-model="form.correo"
            type="email"
            maxlength="150"
            placeholder="Correo"
            aria-label="Correo"
            :class="campo"
          />
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <button
            type="button"
            class="rounded-xl border border-borde-base px-4 py-2"
            @click="abierto = false"
          >
            Cancelar
          </button>
          <button
            type="submit"
            :disabled="guardando"
            data-prueba="cliente-mostrador-guardar"
            class="rounded-xl bg-botica-700 px-4 py-2 text-white disabled:opacity-50"
          >
            Guardar
          </button>
        </div>
      </form>
    </div>
  </div>
</template>
