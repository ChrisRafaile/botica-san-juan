<template>
  <div class="p-4 sm:p-6 lg:p-8 space-y-6">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
      <div>
        <h1 class="text-3xl font-bold text-texto-primario">
          Configuración del Sistema
        </h1>
        <p class="mt-2 text-texto-secundario">
          Datos fiscales del emisor, impresión térmica y ajustes del panel administrativo.
        </p>
      </div>
      <button
        type="button"
        :disabled="guardando || cargandoFiscal"
        data-test="btn-guardar-config"
        class="inline-flex items-center justify-center rounded-xl bg-botica-700 px-4 py-3 text-white shadow-lg shadow-botica-700/20 transition hover:bg-botica-800 disabled:cursor-not-allowed disabled:opacity-60"
        @click="saveSettings"
      >
        <Save class="mr-2 h-5 w-5" />
        {{ guardando ? 'Guardando…' : 'Guardar cambios' }}
      </button>
    </div>

    <div
      v-if="errorFiscal"
      role="alert"
      data-test="error-fiscal"
      class="rounded-xl border border-peligro-300 bg-peligro-50 px-4 py-3 text-sm text-peligro-800"
    >
      {{ errorFiscal }}
    </div>

    <div class="grid gap-6 xl:grid-cols-2">
      <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
        <h2 class="mb-4 flex items-center text-xl font-bold text-texto-primario">
          <Settings class="mr-2 h-6 w-6 text-texto-marca" /> General y Datos Fiscales
        </h2>
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label
              for="cfg-nombre-comercial"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              Nombre comercial
            </label>
            <input
              id="cfg-nombre-comercial"
              v-model="fiscal.nombre_comercial"
              type="text"
              data-test="input-nombre-comercial"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>

          <div>
            <label
              for="cfg-ruc"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              RUC del emisor
            </label>
            <input
              id="cfg-ruc"
              v-model="fiscal.ruc"
              type="text"
              inputmode="numeric"
              maxlength="11"
              data-test="input-ruc"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 font-mono outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
            <p
              v-if="fiscal.ruc && !rucEsValido"
              data-test="hint-ruc-invalido"
              class="mt-1 text-xs text-peligro-600"
            >
              El RUC debe tener 11 dígitos válidos ante SUNAT (prefijo 10, 15, 16, 17 o 20).
            </p>
          </div>

          <div class="sm:col-span-2">
            <label
              for="cfg-razon-social"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              Razón social / Titular
            </label>
            <input
              id="cfg-razon-social"
              v-model="fiscal.razon_social"
              type="text"
              data-test="input-razon-social"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>

          <div class="sm:col-span-2">
            <label
              for="cfg-direccion"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              Dirección fiscal
            </label>
            <input
              id="cfg-direccion"
              v-model="fiscal.direccion"
              type="text"
              data-test="input-direccion"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>

          <div>
            <label
              for="cfg-telefono"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              Teléfono
            </label>
            <input
              id="cfg-telefono"
              v-model="fiscal.telefono"
              type="text"
              data-test="input-telefono"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>

          <div>
            <label
              for="cfg-correo"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              Correo electrónico
            </label>
            <input
              id="cfg-correo"
              v-model="fiscal.correo"
              type="email"
              data-test="input-correo"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>

          <div class="sm:col-span-2">
            <label
              for="cfg-horario"
              class="mb-2 block text-sm font-medium text-texto-secundario"
            >
              Horario de atención
            </label>
            <input
              id="cfg-horario"
              v-model="fiscal.horario"
              type="text"
              data-test="input-horario"
              placeholder="Ej. Lunes a Domingo: 8:00 AM - 10:00 PM"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>
        </div>
      </section>

      <div class="space-y-6">
        <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
          <h2 class="mb-4 flex items-center text-xl font-bold text-texto-primario">
            <Printer class="mr-2 h-6 w-6 text-botica-600" /> Impresora térmica y ticket
          </h2>
          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label
                for="cfg-ancho-ticket"
                class="mb-2 block text-sm font-medium text-texto-secundario"
              >
                Ancho del papel
              </label>
              <select
                id="cfg-ancho-ticket"
                v-model="fiscal.ancho_ticket"
                data-test="select-ancho-ticket"
                class="w-full rounded-xl border border-borde-sutil bg-superficie-elevada px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
              >
                <option value="80mm">
                  80 mm (72.1 mm imprimibles · POS-80C)
                </option>
                <option value="58mm">
                  58 mm (48 mm imprimibles)
                </option>
              </select>
            </div>

            <div>
              <label
                for="cfg-impresora-termica"
                class="mb-2 block text-sm font-medium text-texto-secundario"
              >
                Cola de impresora térmica
              </label>
              <input
                id="cfg-impresora-termica"
                v-model="fiscal.impresora_termica"
                type="text"
                list="colas-impresora-botica"
                data-test="input-impresora-termica"
                placeholder="Ej. F_ELECT METRITO"
                class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
              />
              <datalist id="colas-impresora-botica">
                <option
                  v-for="cola in IMPRESORAS_TERMICAS_BOTICA"
                  :key="cola"
                  :value="cola"
                />
              </datalist>
            </div>

            <div class="sm:col-span-2">
              <p class="mb-2 text-xs font-medium text-texto-terciario">
                Colas detectadas en la botica (clic para elegir):
              </p>
              <div class="flex flex-wrap gap-2">
                <button
                  v-for="cola in IMPRESORAS_TERMICAS_BOTICA"
                  :key="cola"
                  type="button"
                  :data-test="`btn-cola-${cola}`"
                  :class="[
                    'rounded-lg border px-3 py-1.5 text-xs font-semibold transition',
                    fiscal.impresora_termica === cola
                      ? 'border-botica-600 bg-botica-50 text-botica-800'
                      : 'border-borde-sutil bg-superficie-hundida text-texto-secundario hover:border-botica-400',
                  ]"
                  @click="fiscal.impresora_termica = cola"
                >
                  {{ cola }}
                </button>
              </div>
            </div>
          </div>
        </section>

        <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
          <h2 class="mb-4 flex items-center text-xl font-bold text-texto-primario">
            <DollarSign class="mr-2 h-6 w-6 text-exito-600" /> Ventas
          </h2>
          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label
                for="cfg-currency"
                class="mb-2 block text-sm font-medium text-texto-secundario"
              >
                Moneda
              </label>
              <input
                id="cfg-currency"
                v-model="settings.currency"
                type="text"
                class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-exito-500 focus:ring-4 focus:ring-exito-50"
              />
            </div>

            <div>
              <label
                for="cfg-igv"
                class="mb-2 block text-sm font-medium text-texto-secundario"
              >
                IGV (%)
              </label>
              <input
                id="cfg-igv"
                v-model.number="fiscal.igv"
                type="number"
                min="0"
                max="100"
                step="0.5"
                data-test="input-igv"
                class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-exito-500 focus:ring-4 focus:ring-exito-50"
              />
            </div>

            <div
              v-for="field in salesFields"
              :key="field.key"
            >
              <label class="mb-2 block text-sm font-medium text-texto-secundario">{{ field.label }}</label>
              <input
                v-model="settings[field.key]"
                :type="field.type"
                class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-exito-500 focus:ring-4 focus:ring-exito-50"
              />
            </div>
          </div>
        </section>
      </div>
    </div>

    <div class="grid gap-6 xl:grid-cols-2">
      <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
        <h2 class="mb-4 flex items-center text-xl font-bold text-texto-primario">
          <Package class="mr-2 h-6 w-6 text-botica-600" /> Inventario
        </h2>
        <div class="grid gap-4 sm:grid-cols-2">
          <div
            v-for="field in inventoryFields"
            :key="field.key"
          >
            <label class="mb-2 block text-sm font-medium text-texto-secundario">{{ field.label }}</label>
            <input
              v-model="settings[field.key]"
              :type="field.type"
              class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-borde-marca focus:ring-4 focus:ring-botica-500/20"
            />
          </div>
        </div>
      </section>

      <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
        <h2 class="mb-4 flex items-center text-xl font-bold text-texto-primario">
          <Monitor class="mr-2 h-6 w-6 text-alerta-600" /> Sistema
        </h2>
        <div class="space-y-4">
          <div
            v-for="option in systemOptions"
            :key="option.key"
            class="flex items-center justify-between rounded-2xl bg-superficie-hundida px-4 py-4"
          >
            <div>
              <p class="font-semibold text-texto-primario">
                {{ option.label }}
              </p>
              <p class="text-sm text-texto-terciario">
                {{ option.description }}
              </p>
            </div>
            <label class="relative inline-flex cursor-pointer items-center">
              <input
                v-model="settings[option.key]"
                type="checkbox"
                class="sr-only peer"
              />
              <div class="peer h-6 w-11 rounded-full bg-superficie-interactiva-activa after:absolute after:left-[2px] after:top-[2px] after:h-5 after:w-5 after:rounded-full after:bg-superficie-elevada after:transition-all after:content-[''] peer-checked:bg-alerta-600 peer-checked:after:translate-x-full"></div>
            </label>
          </div>
        </div>
      </section>
    </div>

    <ConfigMediosQr />

    <ConfigContabilidad />

    <section class="rounded-2xl bg-superficie-elevada p-6 shadow-lg ring-1 ring-borde-sutil/80">
      <h2 class="mb-4 flex items-center text-xl font-bold text-texto-primario">
        <Users class="mr-2 h-6 w-6 text-texto-marca" /> Usuarios
      </h2>
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div
          v-for="field in userFields"
          :key="field.key"
        >
          <label class="mb-2 block text-sm font-medium text-texto-secundario">{{ field.label }}</label>
          <input
            v-model="settings[field.key]"
            :type="field.type"
            class="w-full rounded-xl border border-borde-sutil px-4 py-3 outline-none transition focus:border-botica-500 focus:ring-4 focus:ring-botica-100"
          />
        </div>
      </div>
    </section>
  </div>
</template>

<script setup lang="ts">
import ConfigMediosQr from '../components/ConfigMediosQr.vue'
import ConfigContabilidad from '../components/ConfigContabilidad.vue'
import { computed, onMounted, reactive, ref } from 'vue'
import { useAdminToast } from '../composables/useAdminToast'
import {
  CONFIGURACION_FISCAL_DEFECTO,
  IMPRESORAS_TERMICAS_BOTICA,
  guardarConfiguracionFiscal,
  obtenerConfiguracionFiscal,
  validarRucSunat,
  type ConfiguracionFiscal,
} from '../services/configuracionFiscal'
import { DollarSign, Monitor, Package, Printer, Save, Settings, Users } from 'lucide-vue-next'

type LocalSettingsKey =
  | 'currency'
  | 'maxDiscount'
  | 'creditLimit'
  | 'lowStockAlert'
  | 'criticalStockAlert'
  | 'expiryAlertDays'
  | 'valuationMethod'
  | 'emailNotifications'
  | 'automaticBackup'
  | 'maintenanceMode'
  | 'detailedLogs'
  | 'maxLoginAttempts'
  | 'lockMinutes'
  | 'minPasswordLength'
  | 'passwordRotationDays'

const storageKey = 'botica-san-juan-admin-settings'
const { notifyError, notifySuccess } = useAdminToast()

const fiscal = reactive<ConfiguracionFiscal>({ ...CONFIGURACION_FISCAL_DEFECTO })
const cargandoFiscal = ref(false)
const guardando = ref(false)
const errorFiscal = ref('')

const rucEsValido = computed(() => validarRucSunat(fiscal.ruc))

const settings = reactive<Record<LocalSettingsKey, string | boolean>>({
  currency: 'PEN',
  maxDiscount: '20',
  creditLimit: '5000',
  lowStockAlert: '10',
  criticalStockAlert: '5',
  expiryAlertDays: '30',
  valuationMethod: 'fifo',
  emailNotifications: true,
  automaticBackup: true,
  maintenanceMode: false,
  detailedLogs: true,
  maxLoginAttempts: '5',
  lockMinutes: '30',
  minPasswordLength: '8',
  passwordRotationDays: '90',
})

const salesFields = [
  { key: 'maxDiscount' as const, label: 'Descuento máximo (%)', type: 'number' },
  { key: 'creditLimit' as const, label: 'Límite de crédito', type: 'number' },
]

const inventoryFields = [
  { key: 'lowStockAlert' as const, label: 'Alerta stock bajo', type: 'number' },
  { key: 'criticalStockAlert' as const, label: 'Alerta stock crítico', type: 'number' },
  { key: 'expiryAlertDays' as const, label: 'Días para vencimiento', type: 'number' },
  { key: 'valuationMethod' as const, label: 'Método de valuación', type: 'text' },
]

const userFields = [
  { key: 'maxLoginAttempts' as const, label: 'Intentos de login', type: 'number' },
  { key: 'lockMinutes' as const, label: 'Bloqueo (minutos)', type: 'number' },
  { key: 'minPasswordLength' as const, label: 'Longitud mínima', type: 'number' },
  { key: 'passwordRotationDays' as const, label: 'Rotación contraseña', type: 'number' },
]

const systemOptions = [
  { key: 'emailNotifications' as const, label: 'Notificaciones por correo', description: 'Recibir alertas por email' },
  { key: 'automaticBackup' as const, label: 'Backup automático', description: 'Copias de seguridad diarias' },
  { key: 'maintenanceMode' as const, label: 'Modo mantenimiento', description: 'Bloquear el acceso temporalmente' },
  { key: 'detailedLogs' as const, label: 'Logs detallados', description: 'Registrar actividad del sistema' },
]

function mensajeDeError(err: unknown): string {
  const respuesta = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data
  const primero = respuesta?.errors ? Object.values(respuesta.errors).flat()[0] : null
  return primero || respuesta?.message || 'No se pudo guardar la configuración fiscal.'
}

const loadLocalSettings = () => {
  if (typeof localStorage === 'undefined') return
  const stored = localStorage.getItem(storageKey)
  if (!stored) return
  try {
    const parsed = JSON.parse(stored) as Partial<Record<LocalSettingsKey, string | boolean>>
    Object.assign(settings, parsed)
  } catch (error) {
    console.error('Invalid stored settings', error)
  }
}

const loadFiscalSettings = async () => {
  cargandoFiscal.value = true
  errorFiscal.value = ''
  try {
    const datos = await obtenerConfiguracionFiscal()
    Object.assign(fiscal, datos)
  } catch {
    errorFiscal.value = 'No se pudo cargar la configuración fiscal desde el servidor.'
  } finally {
    cargandoFiscal.value = false
  }
}

const saveSettings = async () => {
  errorFiscal.value = ''
  if (!validarRucSunat(fiscal.ruc)) {
    errorFiscal.value = 'El RUC ingresado no es válido ante SUNAT (11 dígitos con dígito verificador correcto).'
    notifyError('RUC inválido', errorFiscal.value)
    return
  }

  guardando.value = true
  try {
    const guardado = await guardarConfiguracionFiscal({
      ruc: fiscal.ruc.trim(),
      razon_social: fiscal.razon_social.trim(),
      nombre_comercial: fiscal.nombre_comercial.trim(),
      direccion: fiscal.direccion.trim(),
      telefono: fiscal.telefono.trim(),
      correo: fiscal.correo.trim(),
      horario: fiscal.horario.trim(),
      igv: Number(fiscal.igv),
      ancho_ticket: fiscal.ancho_ticket,
      impresora_termica: fiscal.impresora_termica.trim(),
    })
    Object.assign(fiscal, guardado)

    if (typeof localStorage !== 'undefined') {
      localStorage.setItem(storageKey, JSON.stringify(settings))
    }

    notifySuccess('Configuración guardada', 'Los datos fiscales y de impresora fueron persistidos.')
  } catch (err) {
    errorFiscal.value = mensajeDeError(err)
    notifyError('Error al guardar', errorFiscal.value)
  } finally {
    guardando.value = false
  }
}

loadLocalSettings()
onMounted(loadFiscalSettings)
</script>
