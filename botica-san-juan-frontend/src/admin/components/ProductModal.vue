<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition-opacity duration-300"
      leave-active-class="transition-opacity duration-300"
    >
      <div
        v-if="isOpen"
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-neutro-950/60 p-4 backdrop-blur-sm"
        @click.self="closeModal"
      >
        <Transition
          enter-active-class="transition-all duration-300 ease-out"
          enter-from-class="opacity-0 scale-95 translate-y-4"
          enter-to-class="opacity-100 scale-100 translate-y-0"
          leave-active-class="transition-all duration-300 ease-in"
          leave-from-class="opacity-100 scale-100 translate-y-0"
          leave-to-class="opacity-0 scale-95 translate-y-4"
        >
          <div
            v-if="isOpen"
            class="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-superficie-elevada shadow-2xl"
          >
            <!--
              COLUMNA FLEXIBLE, NO ALTURAS CALCULADAS A MANO
              ---------------------------------------------------------------
              Esto estaba resuelto con `max-h-[calc(90vh-140px)]` en el
              formulario: una constante que daba por hecho que el encabezado y
              el pie sumaban 140 px. Suman cerca de 190 —cada uno lleva `p-6`,
              el encabezado tiene dos líneas de texto y el pie un botón—, así
              que los tres hijos pedían más de 90vh dentro de un contenedor con
              `overflow-hidden`. Lo que sobraba se recortaba por abajo, y lo
              que sobraba era justamente el pie con «Cancelar» y «Actualizar».

              Ahora la aritmética la hace el navegador: encabezado y pie no se
              encogen, y el formulario se queda con lo que reste. El día que
              alguien añada una línea al encabezado, el reparto se ajusta solo.

              `min-h-0` en el formulario no es decorativo: un hijo de flex
              tiene `min-height: auto`, de modo que se niega a encogerse por
              debajo de su contenido y el desplazamiento interno nunca llega a
              activarse. Sin esa clase, este arreglo no funciona.
            -->
            <!-- Header -->
            <div class="flex shrink-0 items-center justify-between border-b border-borde-sutil p-6">
              <div>
                <h2 class="text-2xl font-bold text-texto-primario">
                  {{ props.readonly ? 'Detalles del Producto' : (isEditing ? 'Editar Producto' : 'Nuevo Producto') }}
                </h2>
                <p class="text-texto-secundario mt-1">
                  {{ props.readonly ? 'Información completa del producto' : (isEditing ? 'Modifica la información del producto' : 'Agrega un nuevo producto al catálogo') }}
                </p>
              </div>
              <button
                class="p-2 hover:bg-superficie-interactiva rounded-lg transition-colors"
                @click="closeModal"
              >
                <X class="w-6 h-6 text-texto-terciario" />
              </button>
            </div>

            <!-- Form -->
            <form
              id="formulario-producto"
              class="min-h-0 flex-1 overflow-y-auto p-6"
              @submit.prevent="handleSubmit"
            >
              <div
                v-if="errors.general"
                role="alert"
                class="mb-4 rounded-xl border border-peligro-500/30 bg-peligro-50 px-4 py-3 text-sm text-peligro-700"
              >
                {{ errors.general }}
              </div>
              <div
                v-if="sugerencia.estado !== 'inactiva'"
                role="status"
                data-prueba="sugerencia-codigo"
                class="mb-4 flex items-start gap-2 rounded-xl border px-4 py-3 text-sm"
                :class="sugerencia.estado === 'aplicada'
                  ? 'border-botica-500/30 bg-botica-50 text-botica-800 dark:bg-botica-500/10 dark:text-botica-300'
                  : 'border-borde-sutil bg-superficie-hundida text-texto-secundario'"
              >
                <Sparkles class="mt-0.5 size-4 shrink-0" />
                <span v-if="sugerencia.estado === 'buscando'">
                  Buscando el código {{ sugerencia.codigo }} en bases públicas de productos…
                </span>
                <span v-else-if="sugerencia.estado === 'aplicada'">
                  Datos sugeridos por {{ nombreFuente(sugerencia.fuente) }} para el código {{ sugerencia.codigo }}.
                  Revísalos y corrígelos antes de guardar.
                </span>
                <span v-else>
                  El código {{ sugerencia.codigo }} no aparece en bases públicas: completa los datos a mano.
                </span>
              </div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <!-- Columna Izquierda -->
                <div class="space-y-6">
                  <!-- Nombre -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Nombre del Producto *
                    </label>
                    <input
                      v-model="form.nombre"
                      type="text"
                      required
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Ej: Paracetamol 500mg"
                    />
                    <p
                      v-if="errors.nombre"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.nombre }}
                    </p>
                  </div>

                  <!-- Concentración -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Concentración
                    </label>
                    <input
                      v-model="form.concentracion"
                      type="text"
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Ej: 500mg"
                    />
                  </div>

                  <!-- Laboratorio -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Laboratorio *
                    </label>
                    <input
                      v-model="form.laboratorio"
                      type="text"
                      required
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Ej: Pfizer"
                    />
                    <p
                      v-if="errors.laboratorio"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.laboratorio }}
                    </p>
                  </div>

                  <!-- Presentación -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Presentación *
                    </label>
                    <input
                      v-model="form.presentacion"
                      type="text"
                      required
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Ej: Tabletas"
                    />
                    <p
                      v-if="errors.presentacion"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.presentacion }}
                    </p>
                  </div>

                  <!-- Categoría -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Categoría
                    </label>
                    <select
                      v-model="form.categoria_id"
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                    >
                      <option value="">
                        Sin categoría
                      </option>
                      <option
                        v-for="category in (props.categories || [])"
                        :key="category.id"
                        :value="String(category.id)"
                      >
                        {{ category.name }}
                      </option>
                    </select>
                  </div>

                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Subcategoría
                    </label>
                    <select
                      v-model="form.subcategoria_id"
                      :disabled="props.readonly || !form.categoria_id"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                    >
                      <option value="">
                        {{ form.categoria_id ? 'Sin subcategoría' : 'Primero selecciona una categoría' }}
                      </option>
                      <option
                        v-for="subcategory in filteredSubcategories"
                        :key="subcategory.id"
                        :value="String(subcategory.id)"
                      >
                        {{ subcategory.name }}
                      </option>
                    </select>
                  </div>

                  <!-- Tipo de venta. Antes ofrecía "Medicamentos / Suplementos /
                       Higiene...", que repetía la Categoría y no coincidía con
                       ningún valor guardado (SYSVGES escribe UNIDAD, FRASCO,
                       CAJA...): al editar salía vacío y, por ser obligatorio,
                       impedía guardar. -->
                  <div>
                    <label
                      for="tipo-venta"
                      class="block text-sm font-medium text-texto-secundario mb-2"
                    >
                      Tipo de venta *
                    </label>
                    <select
                      id="tipo-venta"
                      v-model="form.tipo"
                      required
                      :disabled="props.readonly"
                      data-test="tipo-venta"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                    >
                      <option value="">
                        Seleccionar tipo
                      </option>
                      <option
                        v-for="opcion in opcionesTipo"
                        :key="opcion"
                        :value="opcion"
                      >
                        {{ etiquetaTipo(opcion) }}
                      </option>
                    </select>
                    <p
                      v-if="errors.tipo"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.tipo }}
                    </p>
                  </div>
                </div>

                <!-- Columna Derecha -->
                <div class="space-y-6">
                  <!-- Precio -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Precio (S/) *
                    </label>
                    <input
                      v-model.number="form.precio"
                      type="number"
                      step="0.01"
                      min="0"
                      required
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="0.00"
                    />
                    <p
                      v-if="errors.precio"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.precio }}
                    </p>
                    <!-- Utilidad: en ambos sentidos. Cambiar el % recalcula el
                         precio; cambiar el precio recalcula el %. -->
                    <div
                      v-if="!props.readonly"
                      class="mt-2 flex flex-wrap items-center gap-2 text-sm"
                      data-test="utilidad"
                    >
                      <span class="text-texto-secundario">Costo unitario</span>
                      <input
                        v-model="costoUtilidad"
                        type="number"
                        step="0.0001"
                        min="0"
                        aria-label="Costo unitario para calcular la utilidad"
                        data-test="utilidad-costo"
                        class="h-9 w-24 rounded-lg border border-borde-base px-2"
                      />
                      <span class="text-texto-secundario">Utilidad %</span>
                      <input
                        :value="utilidad ?? ''"
                        type="number"
                        step="0.1"
                        :disabled="!(Number(costoUtilidad) > 0)"
                        aria-label="Utilidad por ciento"
                        data-test="utilidad-pct"
                        class="h-9 w-20 rounded-lg border border-borde-base px-2 disabled:opacity-50"
                        :class="(utilidad ?? 0) < 0 ? 'text-peligro-600' : ''"
                        @change="cambiarUtilidad(($event.target as HTMLInputElement).value)"
                      />
                      <span
                        v-if="costoDesde"
                        class="text-xs text-texto-terciario"
                      >{{ costoDesde }}</span>
                    </div>
                  </div>

                  <div class="rounded-lg border border-borde-sutil p-4 space-y-3">
                    <p class="text-sm font-semibold text-texto-primario">
                      Unidades Multiples (Fase 4)
                    </p>

                    <div>
                      <label class="block text-sm font-medium text-texto-secundario mb-2">
                        Unidad Base
                      </label>
                      <select
                        v-model="form.unidad_base"
                        :disabled="props.readonly"
                        class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      >
                        <option value="unidad">
                          Unidad
                        </option>
                        <option value="blister">
                          Blister
                        </option>
                        <option value="caja">
                          Caja
                        </option>
                      </select>
                    </div>

                    <label class="inline-flex items-center gap-2 text-sm text-texto-secundario">
                      <input
                        v-model="form.venta_fraccionada"
                        type="checkbox"
                        :disabled="props.readonly"
                        class="h-4 w-4"
                      />
                      Permitir venta por fraccion
                    </label>

                    <div
                      v-if="form.venta_fraccionada"
                      class="grid grid-cols-1 md:grid-cols-2 gap-3"
                    >
                      <div>
                        <label class="block text-sm font-medium text-texto-secundario mb-2">
                          Unidades por blister
                        </label>
                        <input
                          v-model.number="form.unidades_por_blister"
                          type="number"
                          min="1"
                          :disabled="props.readonly"
                          class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                        />
                      </div>

                      <div>
                        <label class="block text-sm font-medium text-texto-secundario mb-2">
                          {{ Number(form.unidades_por_blister) > 1 ? 'Blísteres por caja' : 'Unidades por caja' }}
                        </label>
                        <input
                          v-model.number="form.blisters_por_caja"
                          type="number"
                          min="1"
                          :disabled="props.readonly"
                          class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                        />
                        <p class="mt-1 text-xs text-texto-terciario">
                          Una caja = {{ Math.max(1, Number(form.unidades_por_blister) || 1) * (Number(form.blisters_por_caja) || 1) }} unidades.
                          Unidades por blíster en 1 = sin blíster.
                        </p>
                      </div>

                      <div>
                        <label class="block text-sm font-medium text-texto-secundario mb-2">
                          Precio por blister (S/)
                        </label>
                        <input
                          v-model.number="form.precio_blister"
                          type="number"
                          step="0.01"
                          min="0"
                          :disabled="props.readonly"
                          class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                        />
                      </div>

                      <div>
                        <label class="block text-sm font-medium text-texto-secundario mb-2">
                          Precio por caja (S/)
                        </label>
                        <input
                          v-model.number="form.precio_caja"
                          type="number"
                          step="0.01"
                          min="0"
                          :disabled="props.readonly"
                          class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                        />
                      </div>
                    </div>
                  </div>

                  <div>
                    <label
                      for="campo-codigo-barras"
                      class="block text-sm font-medium text-texto-secundario mb-2"
                    >
                      Código de barras
                    </label>
                    <div class="flex gap-2">
                      <input
                        id="campo-codigo-barras"
                        v-model="form.codigo_barras"
                        type="text"
                        inputmode="numeric"
                        autocomplete="off"
                        data-lector-codigo
                        data-prueba="campo-codigo-barras"
                        :disabled="props.readonly"
                        class="w-full px-4 py-3 border border-borde-base rounded-lg font-mono focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                        :class="codigoRecienLeido ? 'ring-2 ring-exito-500/60' : ''"
                        placeholder="Escanéalo con el lector o la cámara"
                      />
                      <button
                        v-if="!props.readonly"
                        type="button"
                        class="shrink-0 rounded-lg border border-borde-base px-3 text-texto-secundario hover:bg-superficie-interactiva"
                        title="Escanear con cámara"
                        aria-label="Escanear código de barras con cámara"
                        @click="escanerAbierto = true"
                      >
                        <ScanBarcode class="size-5" />
                      </button>
                      <button
                        v-if="!props.readonly && form.codigo_barras"
                        type="button"
                        class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-borde-base px-3 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva"
                        title="Borrar el código y volver a escanearlo con la cámara"
                        aria-label="Re-escanear: borrar el código y abrir la cámara"
                        data-prueba="reescanear-codigo"
                        @click="reescanearCodigo"
                      >
                        <RotateCcw
                          class="size-4"
                          aria-hidden="true"
                        />
                        <span class="hidden sm:inline">Re‑escanear</span>
                      </button>
                    </div>
                    <p
                      v-if="errors.codigo_barras"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.codigo_barras }}
                    </p>
                    <p
                      v-else-if="codigoRecienLeido"
                      class="mt-1 text-sm text-exito-700"
                      role="status"
                    >
                      Código leído: revísalo y guarda para asignarlo.
                    </p>
                    <EscanerCamara
                      :abierto="escanerAbierto"
                      titulo="Escanear código del producto"
                      permitir-foto
                      @leido="asignarCodigo"
                      @foto="aceptarArchivo"
                      @close="escanerAbierto = false"
                    />
                  </div>

                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Código DIGEMID
                    </label>
                    <input
                      v-model="form.codigo_digemid"
                      type="text"
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Código regulatorio"
                    />
                  </div>

                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Principio Activo
                    </label>
                    <!-- Autocompleta con los que ya existen: así "PARACETAMOL" no
                         termina escrito de cinco maneras distintas. -->
                    <input
                      v-model="form.principio_activo"
                      type="text"
                      list="principios-activos"
                      autocomplete="off"
                      maxlength="255"
                      :disabled="props.readonly"
                      data-test="principio-activo"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Ej: Paracetamol"
                      @focus="cargarPrincipiosActivos()"
                    />
                    <datalist id="principios-activos">
                      <option
                        v-for="pa in principiosActivos"
                        :key="pa"
                        :value="pa"
                      />
                    </datalist>
                  </div>

                  <div>
                    <label
                      for="indicaciones"
                      class="block text-sm font-medium text-texto-secundario mb-2"
                    >
                      Indicaciones / dosis rápida
                    </label>
                    <textarea
                      id="indicaciones"
                      v-model="form.indicaciones"
                      rows="2"
                      maxlength="500"
                      :disabled="props.readonly"
                      data-test="indicaciones"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Ej: 1 tableta cada 8 horas después de los alimentos"
                    />
                    <p class="mt-1 text-xs text-texto-terciario">
                      Se muestra en el Punto de venta al buscar el producto.
                    </p>
                  </div>

                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Laboratorio Fabricante
                    </label>
                    <input
                      v-model="form.laboratorio_fabricante"
                      type="text"
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Laboratorio fabricante"
                    />
                  </div>

                  <div>
                    <label class="inline-flex items-center gap-2 text-sm text-texto-secundario mt-2">
                      <input
                        v-model="form.requiere_receta"
                        type="checkbox"
                        :disabled="props.readonly"
                        class="h-4 w-4"
                      />
                      Requiere receta médica
                    </label>
                  </div>

                  <!-- Afectación del IGV (catálogo 07 de la SUNAT) -->
                  <div>
                    <label
                      for="producto-igv"
                      class="block text-sm font-medium text-texto-secundario mb-2"
                    >Afectación IGV</label>
                    <select
                      id="producto-igv"
                      v-model="form.tipo_afectacion_igv"
                      data-prueba="producto-igv"
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                    >
                      <option value="10">
                        Gravado (18 %)
                      </option>
                      <option value="20">
                        Exonerado
                      </option>
                      <option value="30">
                        Inafecto
                      </option>
                    </select>
                    <p
                      v-if="errors.tipo_afectacion_igv"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.tipo_afectacion_igv }}
                    </p>
                    <p
                      v-if="form.tipo_afectacion_igv !== '10'"
                      class="mt-1 text-xs text-texto-secundario"
                    >
                      Confírmalo con el contador: cambia el IGV de la boleta.
                    </p>
                  </div>

                  <!-- Stock -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Stock *
                    </label>
                    <input
                      v-model.number="form.stock"
                      data-prueba="producto-stock"
                      type="number"
                      min="0"
                      required
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="0"
                    />
                    <p
                      v-if="errors.stock"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors.stock }}
                    </p>
                  </div>

                  <!-- Lote del stock inicial (solo al crear). Sin lote, el
                       stock no tenía vencimiento ni cuadraba con los lotes. -->
                  <fieldset
                    v-if="!isEditing && !props.readonly"
                    class="rounded-lg border border-borde-sutil p-4"
                    data-prueba="lote-inicial"
                  >
                    <legend class="px-1 text-sm font-medium text-texto-secundario">
                      Lote y vencimiento inicial
                      <span class="font-normal text-texto-terciario">(opcional)</span>
                    </legend>
                    <div class="grid gap-3 sm:grid-cols-3">
                      <div>
                        <label
                          for="lote-inicial-codigo"
                          class="mb-1 block text-xs font-medium text-texto-secundario"
                        >N° Lote</label>
                        <input
                          id="lote-inicial-codigo"
                          v-model="loteInicial.codigo"
                          type="text"
                          maxlength="60"
                          data-prueba="lote-inicial-codigo"
                          placeholder="LOTE-INICIAL"
                          class="w-full rounded-lg border border-borde-base px-3 py-2 uppercase focus:border-transparent focus:ring-2 focus:ring-botica-500/20"
                        />
                      </div>
                      <div>
                        <label
                          for="lote-inicial-vencimiento"
                          class="mb-1 block text-xs font-medium text-texto-secundario"
                        >Fecha de vencimiento</label>
                        <input
                          id="lote-inicial-vencimiento"
                          v-model="loteInicial.vencimiento"
                          type="date"
                          data-prueba="lote-inicial-vencimiento"
                          class="w-full rounded-lg border border-borde-base px-3 py-2 focus:border-transparent focus:ring-2 focus:ring-botica-500/20"
                        />
                      </div>
                      <div>
                        <label
                          for="lote-inicial-costo"
                          class="mb-1 block text-xs font-medium text-texto-secundario"
                        >Costo unitario (S/)</label>
                        <input
                          id="lote-inicial-costo"
                          v-model="loteInicial.costo"
                          type="number"
                          min="0"
                          step="0.0001"
                          data-prueba="lote-inicial-costo"
                          placeholder="0.00"
                          class="w-full rounded-lg border border-borde-base px-3 py-2 focus:border-transparent focus:ring-2 focus:ring-botica-500/20"
                        />
                      </div>
                    </div>
                    <p class="mt-2 text-xs text-texto-terciario">
                      Si registra stock, entra en este lote. Sin número se usa «LOTE-INICIAL».
                    </p>
                    <p
                      v-for="campo in ['lote_inicial_codigo', 'lote_inicial_vencimiento', 'lote_inicial_costo']"
                      v-show="errors[campo]"
                      :key="campo"
                      class="mt-1 text-sm text-peligro-600"
                    >
                      {{ errors[campo] }}
                    </p>
                  </fieldset>

                  <!-- Imagen -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Imagen del Producto
                    </label>
                    <div class="space-y-3">
                      <!-- Preview de imagen actual.
                           Aquí había DOS fallos, no uno. El `src` recibía la
                           ruta tal cual la guarda la base (`images/foo.png`),
                           que el navegador resuelve contra el origen de la
                           PÁGINA y no contra el de la API: por eso la imagen
                           salía rota incluso cuando el archivo existía. Y
                           encima no había respaldo, así que el fallo se veía
                           como el icono de archivo roto del navegador.
                           `ImagenConRespaldo` resuelve la ruta y garantiza que
                           debajo siempre haya algo pintado. -->
                      <div
                        v-if="tieneImagenPrevia"
                        class="relative"
                      >
                        <ImagenConRespaldo
                          :ruta="currentImage"
                          :alt="`Imagen de ${form.nombre || 'el producto'}`"
                          carga="eager"
                          clase-contenedor="w-full h-32 rounded-lg border border-borde-sutil bg-superficie-hundida"
                          clase-imagen="h-32 w-full object-contain"
                        />
                        <button
                          v-if="!props.readonly"
                          type="button"
                          aria-label="Quitar imagen"
                          class="absolute top-2 right-2 bg-peligro-500 text-white p-1 rounded-full hover:bg-peligro-600 transition-colors"
                          @click="removeImage"
                        >
                          <X class="w-4 h-4" />
                        </button>
                        <div
                          v-if="procesandoImagen"
                          class="absolute inset-0 flex items-center justify-center rounded-lg bg-superficie-elevada/70 text-sm text-texto-secundario"
                          role="status"
                        >
                          <div class="mr-2 size-4 animate-spin rounded-full border-b-2 border-botica-600"></div>
                          Preparando imagen…
                        </div>
                      </div>

                      <!-- Quitar fondo: solo sobre una foto nueva (se trabaja
                           con el original, así se puede deshacer). -->
                      <div
                        v-if="imagenOriginal && !props.readonly"
                        class="flex flex-wrap items-center gap-2"
                      >
                        <button
                          type="button"
                          data-prueba="quitar-fondo"
                          class="inline-flex items-center gap-2 rounded-lg border border-borde-base px-3 py-1.5 text-sm font-medium text-texto-secundario hover:bg-superficie-interactiva disabled:opacity-50"
                          :disabled="procesandoImagen"
                          @click="alternarFondo"
                        >
                          <Eraser
                            v-if="!fondoQuitado"
                            class="size-4"
                          />
                          <Undo2
                            v-else
                            class="size-4"
                          />
                          {{ fondoQuitado ? 'Restaurar fondo' : 'Quitar fondo' }}
                        </button>
                        <span class="text-xs text-texto-terciario">
                          Se guardará en WebP de 600×600 px sobre fondo blanco.
                        </span>
                      </div>

                      <!-- Botones de carga de imagen -->
                      <div class="flex gap-2">
                        <!-- Zona de arrastrar y soltar: en la app de escritorio
                             funciona porque tauri.conf.json apaga dragDropEnabled. -->
                        <div
                          data-prueba="zona-imagen"
                          class="flex-1 border-2 border-dashed rounded-lg p-4 text-center hover:border-botica-400 transition-colors"
                          :class="arrastrandoImagen > 0 && !props.readonly
                            ? 'border-botica-500 bg-botica-50 dark:bg-botica-500/10'
                            : 'border-borde-base'"
                          @dragenter.prevent="arrastrandoImagen++"
                          @dragleave.prevent="arrastrandoImagen = Math.max(0, arrastrandoImagen - 1)"
                          @dragover.prevent
                          @drop.prevent="alSoltarImagen"
                        >
                          <input
                            ref="fileInput"
                            type="file"
                            accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
                            class="hidden"
                            @change="handleFileChange"
                          />
                          <div
                            class="cursor-pointer"
                            :class="{ 'cursor-not-allowed opacity-50': props.readonly }"
                            @click="props.readonly ? null : fileInput?.click()"
                          >
                            <Upload class="w-6 h-6 text-texto-terciario mx-auto mb-2" />
                            <p class="text-xs text-texto-secundario">
                              Arrastra una imagen o haz clic para elegirla
                            </p>
                          </div>
                        </div>
                        <button
                          type="button"
                          class="px-4 py-2 bg-exito-700 text-white rounded-lg hover:bg-exito-700 transition-colors flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
                          :disabled="props.readonly"
                          @click="props.readonly ? null : openPhotoCapture()"
                        >
                          <Camera class="w-4 h-4" />
                          Tomar Foto
                        </button>
                      </div>
                      <p class="text-xs text-texto-terciario">
                        JPG, PNG o WebP hasta 10 MB: se ajusta solo a 600×600 px sobre fondo blanco.
                      </p>
                      <p
                        v-if="errors.imagen"
                        class="mt-1 text-xs text-peligro-600"
                      >
                        {{ errors.imagen }}
                      </p>
                    </div>
                  </div>

                  <!-- Información adicional -->
                  <div>
                    <label class="block text-sm font-medium text-texto-secundario mb-2">
                      Información Adicional
                    </label>
                    <textarea
                      v-model="form.adicional"
                      rows="3"
                      :disabled="props.readonly"
                      class="w-full px-4 py-3 border border-borde-base rounded-lg focus:ring-2 focus:ring-botica-500/20 focus:border-transparent transition-all resize-none disabled:bg-superficie-interactiva disabled:cursor-not-allowed"
                      placeholder="Información adicional del producto..."
                    ></textarea>
                  </div>
                </div>
              </div>

              <!-- Loading state -->
              <div
                v-if="loading"
                class="flex items-center justify-center py-8"
              >
                <div class="animate-spin rounded-full h-8 w-8 border-b-2 border-botica-600"></div>
                <span class="ml-3 text-texto-secundario">
                  {{ isEditing ? 'Actualizando producto...' : 'Creando producto...' }}
                </span>
              </div>
            </form>

            <!-- Footer. `shrink-0`: nunca cede espacio, así que no se recorta. -->
            <div class="flex shrink-0 items-center justify-end gap-3 border-t border-borde-sutil bg-superficie-hundida p-6">
              <button
                type="button"
                class="px-6 py-2 text-texto-secundario bg-superficie-elevada border border-borde-base rounded-lg hover:bg-superficie-hundida transition-colors font-medium"
                @click="closeModal"
              >
                {{ props.readonly ? 'Cerrar' : 'Cancelar' }}
              </button>
              <!--
                `type="submit"` con `form=` en lugar de un `@click` suelto: el
                botón vive fuera del <form> porque está en el pie, y sin el
                atributo no era un botón de envío. Consecuencia práctica: pulsar
                Intro en cualquier campo no guardaba, y el navegador no aplicaba
                la validación nativa del formulario.
              -->
              <button
                v-if="!props.readonly"
                type="submit"
                form="formulario-producto"
                class="px-6 py-2 bg-botica-700 text-white rounded-lg hover:bg-botica-800 disabled:opacity-50 disabled:cursor-not-allowed transition-colors font-medium flex items-center gap-2"
                :disabled="loading || procesandoImagen || !isFormValid"
              >
                <Save
                  v-if="!loading"
                  class="w-4 h-4"
                />
                <div
                  v-else
                  class="animate-spin rounded-full h-4 w-4 border-b-2 border-white"
                ></div>
                {{ isEditing ? 'Actualizar' : 'Crear' }} Producto
              </button>
            </div>
          </div>
        </Transition>
      </div>
    </Transition>

    <!-- Photo Capture Modal -->
    <Transition
      enter-active-class="transition-opacity duration-300"
      leave-active-class="transition-opacity duration-300"
    >
      <div
        v-if="showPhotoCapture"
        class="fixed inset-0 z-50 flex items-center justify-center bg-neutro-950/60 backdrop-blur-sm"
        @click.self="showPhotoCapture = false"
      >
        <Transition
          enter-active-class="transition-all duration-300 ease-out"
          enter-from-class="opacity-0 scale-95 translate-y-4"
          enter-to-class="opacity-100 scale-100 translate-y-0"
          leave-active-class="transition-all duration-300 ease-in"
          leave-from-class="opacity-100 scale-100 translate-y-0"
          leave-to-class="opacity-0 scale-95 translate-y-4"
        >
          <div
            v-if="showPhotoCapture"
            class="bg-superficie-elevada rounded-2xl shadow-2xl max-w-lg w-full mx-4 p-6"
          >
            <div class="flex items-center justify-between mb-4">
              <h3 class="text-lg font-semibold text-texto-primario">
                Tomar Foto
              </h3>
              <button
                class="p-1 hover:bg-superficie-interactiva rounded-lg transition-colors"
                @click="showPhotoCapture = false"
              >
                <X class="w-5 h-5 text-texto-terciario" />
              </button>
            </div>
            <PhotoCapture
              @photo-captured="onPhotoCaptured"
              @error="onPhotoCaptureError"
            />
          </div>
        </Transition>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup lang="ts">
import { ref, computed, watch, nextTick } from 'vue'
import { X, Upload, Save, Camera, ScanBarcode, Eraser, Undo2, Sparkles, RotateCcw } from 'lucide-vue-next'
import EscanerCamara from './EscanerCamara.vue'
import { useLectorCodigoBarras } from '../composables/useLectorCodigoBarras'

import ImagenConRespaldo from '@/components/ImagenConRespaldo.vue'
import api from '@/services/api'
import PhotoCapture from '@/components/PhotoCapture.vue'
import { urlDeMedia } from '@/utils/media'
import { estandarizarImagen } from '../utils/imagenProducto'
import { buscarSugerenciaCodigo, type SugerenciaCodigo } from '../utils/sugerenciaCodigo'
import { precioPorUtilidad, utilidadPct } from '../utils/compras'

// Props
interface Props {
  isOpen: boolean
  product?: Product | null
  categories?: Category[]
  subcategories?: Subcategory[]
  readonly?: boolean
  /** Código leído en el catálogo para asignarlo a un producto que no lo tiene. */
  codigoInicial?: string | null
  /** Foto tomada desde el escáner, para precargarla como imagen del producto. */
  fotoInicial?: File | null
}

const props = withDefaults(defineProps<Props>(), {
  product: null,
  readonly: false,
  codigoInicial: null,
  fotoInicial: null
})

// Emits
const emit = defineEmits<{
  close: []
  saved: [product: Product]
}>()

// Interfaces
interface Product {
  id: number
  nombre: string
  concentracion: string
  adicional: string
  laboratorio: string
  presentacion: string
  tipo: string
  categoria_id?: number | null
  subcategoria_id?: number | null
  codigo_digemid?: string | null
  codigo_barras?: string | null
  principio_activo?: string | null
  indicaciones?: string | null
  requiere_receta?: boolean
  laboratorio_fabricante?: string | null
  tipo_afectacion_igv?: '10' | '20' | '30' | null
  base_legal_exoneracion?: string | null
  unidad_base?: 'unidad' | 'blister' | 'caja'
  venta_fraccionada?: boolean
  unidades_por_blister?: number | null
  blisters_por_caja?: number | null
  precio_blister?: string | number | null
  precio_caja?: string | number | null
  stock: number
  precio: string
  imagen?: string
  created_at?: string
  updated_at?: string
}

interface Category {
  id: number
  name: string
}

interface Subcategory {
  id: number
  categoria_id: number
  name: string
}

// Form state
const form = ref({
  nombre: '',
  concentracion: '',
  adicional: '',
  laboratorio: '',
  presentacion: '',
  categoria_id: '',
  subcategoria_id: '',
  tipo: '',
  codigo_digemid: '',
  codigo_barras: '',
  principio_activo: '',
  indicaciones: '',
  requiere_receta: false,
  laboratorio_fabricante: '',
  tipo_afectacion_igv: '10',
  base_legal_exoneracion: '',
  unidad_base: 'unidad',
  venta_fraccionada: false,
  unidades_por_blister: 1,
  blisters_por_caja: 1,
  precio_blister: '',
  precio_caja: '',
  stock: 0,
  precio: ''
})

const errors = ref<Record<string, string>>({})
/* Lote del stock inicial: va aparte del formulario porque solo se envía al
   crear un producto con stock. */
const loteInicial = ref({ codigo: '', vencimiento: '', costo: '' as string | number })

/* ---- Utilidad % ----------------------------------------------------------
   La ficha no guarda costo: se toma el del último lote con costo (el
   servidor lo da como `costo_referencia`) o, al crear, el del lote inicial.
   Se puede escribir otro para simular. */
const costoUtilidad = ref<string | number>('')
const costoDesde = ref('')

const utilidad = computed(() => utilidadPct(Number(costoUtilidad.value), Number(form.value.precio)))

function cambiarUtilidad(valor: string) {
  if (valor === '' || !Number.isFinite(Number(valor)) || !(Number(costoUtilidad.value) > 0)) return
  form.value.precio = precioPorUtilidad(Number(costoUtilidad.value), Number(valor)).toFixed(2)
}

async function cargarCostoReferencia(id: number) {
  try {
    const { data } = await api.get(`/productos/${id}`, { headers: { 'X-Silenciar-Aviso': '1' } })
    const costo = Number((data?.data ?? data)?.costo_referencia)
    if (costo > 0 && costoUtilidad.value === '') {
      costoUtilidad.value = costo
      costoDesde.value = 'del último lote'
    }
  } catch {
    /* Sin costo de referencia el campo queda para escribirlo a mano. */
  }
}

watch(() => loteInicial.value.costo, (costo) => {
  if (!isEditing.value && costo !== '' && Number(costo) > 0) {
    costoUtilidad.value = costo
    costoDesde.value = 'del lote inicial'
  }
})

/* Principios activos ya registrados, para el autocompletado. Se piden una
   vez, al enfocar el campo. */
const principiosActivos = ref<string[]>([])
let principiosCargados = false

async function cargarPrincipiosActivos() {
  if (principiosCargados) return
  principiosCargados = true
  try {
    const { data } = await api.get<{ data: string[] } | string[]>('/productos-principios-activos', {
      headers: { 'X-Silenciar-Aviso': '1' },
    })
    principiosActivos.value = Array.isArray(data) ? data : data.data ?? []
  } catch {
    principiosCargados = false
  }
}
const loading = ref(false)
const fileInput = ref<HTMLInputElement>()
const selectedFile = ref<File | null>(null)
const currentImage = ref<string>('')
const removingImage = ref(false)
const showPhotoCapture = ref(false)
const hydratingForm = ref(false)

/* Unidades de venta que usa el catálogo importado de SYSVGES. */
const TIPOS_VENTA = ['UNIDAD', 'CAJA', 'BLISTER', 'FRASCO', 'TUBO', 'SOBRE', 'AMPOLLA', 'TABLETA', 'LATAS']

/* Incluye siempre el tipo del producto que se edita, aunque sea uno raro:
   si no estuviera entre las opciones, el select lo mostraría vacío. */
const opcionesTipo = computed(() => {
  const actual = (form.value.tipo || '').trim()
  return actual && !TIPOS_VENTA.includes(actual) ? [actual, ...TIPOS_VENTA] : TIPOS_VENTA
})

const etiquetaTipo = (tipo: string) => tipo.charAt(0) + tipo.slice(1).toLowerCase()

// Computed
const isEditing = computed(() => !!props.product)
const tieneImagenPrevia = computed(() => Boolean(urlDeMedia(currentImage.value)))
const isFormValid = computed(() => {
  return form.value.nombre.trim() &&
         form.value.laboratorio.trim() &&
         form.value.presentacion.trim() &&
         form.value.tipo &&
         form.value.stock >= 0 &&
         Number(form.value.precio) > 0
})

const filteredSubcategories = computed(() => {
  if (!form.value.categoria_id) return []
  const categoryId = Number(form.value.categoria_id)
  return (props.subcategories || []).filter(subcategory => subcategory.categoria_id === categoryId)
})

// Methods
const resetForm = () => {
  form.value = {
    nombre: '',
    concentracion: '',
    adicional: '',
    laboratorio: '',
    presentacion: '',
    categoria_id: '',
    subcategoria_id: '',
    tipo: '',
    codigo_digemid: '',
    codigo_barras: '',
    principio_activo: '',
  indicaciones: '',
    requiere_receta: false,
    laboratorio_fabricante: '',
    tipo_afectacion_igv: '10',
    base_legal_exoneracion: '',
    unidad_base: 'unidad',
    venta_fraccionada: false,
    unidades_por_blister: 1,
    blisters_por_caja: 1,
    precio_blister: '',
    precio_caja: '',
    stock: 0,
    precio: ''
  }
  errors.value = {}
  loteInicial.value = { codigo: '', vencimiento: '', costo: '' }
  selectedFile.value = null
  currentImage.value = ''
  removingImage.value = false
  imagenOriginal.value = null
  fondoQuitado.value = false
}

const loadProduct = () => {
  if (props.product) {
    hydratingForm.value = true
    form.value = {
      nombre: props.product.nombre,
      concentracion: props.product.concentracion,
      adicional: props.product.adicional,
      laboratorio: props.product.laboratorio,
      presentacion: props.product.presentacion,
      categoria_id: props.product.categoria_id ? String(props.product.categoria_id) : '',
      subcategoria_id: props.product.subcategoria_id ? String(props.product.subcategoria_id) : '',
      tipo: (props.product.tipo || '').trim().toUpperCase(),
      codigo_digemid: props.product.codigo_digemid || '',
      codigo_barras: props.product.codigo_barras || props.codigoInicial || '',
      principio_activo: props.product.principio_activo || '',
      indicaciones: props.product.indicaciones || '',
      requiere_receta: Boolean(props.product.requiere_receta),
      laboratorio_fabricante: props.product.laboratorio_fabricante || '',
      tipo_afectacion_igv: props.product.tipo_afectacion_igv || '10',
      base_legal_exoneracion: props.product.base_legal_exoneracion || '',
      unidad_base: props.product.unidad_base || 'unidad',
      venta_fraccionada: Boolean(props.product.venta_fraccionada),
      unidades_por_blister: props.product.unidades_por_blister || 1,
      blisters_por_caja: props.product.blisters_por_caja || 1,
      precio_blister: props.product.precio_blister !== null && props.product.precio_blister !== undefined
        ? String(props.product.precio_blister)
        : '',
      precio_caja: props.product.precio_caja !== null && props.product.precio_caja !== undefined
        ? String(props.product.precio_caja)
        : '',
      stock: props.product.stock,
      precio: props.product.precio
    }
    currentImage.value = props.product.imagen || ''
    removingImage.value = false
    imagenOriginal.value = null
    fondoQuitado.value = false
    nextTick(() => {
      hydratingForm.value = false
    })
  }
}

const validateForm = () => {
  errors.value = {}

  if (!form.value.nombre.trim()) {
    errors.value.nombre = 'El nombre es requerido'
  }

  if (!form.value.laboratorio.trim()) {
    errors.value.laboratorio = 'El laboratorio es requerido'
  }

  if (!form.value.presentacion.trim()) {
    errors.value.presentacion = 'La presentación es requerida'
  }

  if (!form.value.tipo) {
    errors.value.tipo = 'El tipo es requerido'
  }

  if (form.value.stock < 0) {
    errors.value.stock = 'El stock no puede ser negativo'
  }

  if (Number(form.value.precio) <= 0) {
    errors.value.precio = 'El precio debe ser mayor a 0'
  }

  return Object.keys(errors.value).length === 0
}

const TIPOS_IMAGEN_PERMITIDOS = new Set(['image/jpeg', 'image/png', 'image/webp'])
const EXTENSIONES_PERMITIDAS = /\.(jpe?g|png|webp)$/i
/** Lo que acepta el servidor. */
const MAX_TAMANO_IMAGEN_BYTES = 2 * 1024 * 1024
/** Lo que se acepta para estandarizar en el navegador (fotos de celular). */
const MAX_TAMANO_ORIGINAL_BYTES = 10 * 1024 * 1024

const arrastrandoImagen = ref(0)
/** Foto tal como llegó: «Quitar fondo» y «Restaurar fondo» parten de ella. */
const imagenOriginal = ref<File | null>(null)
const fondoQuitado = ref(false)
const procesandoImagen = ref(false)
/** Proceso de imagen en curso; guardar lo espera para no enviar a medias. */
let imagenEnProceso: Promise<void> | null = null

function mostrarVistaPrevia(archivo: Blob): void {
  const reader = new FileReader()
  reader.onload = (e) => {
    currentImage.value = (e.target?.result as string) || ''
  }
  reader.readAsDataURL(archivo)
}

/**
 * Lleva la foto al estándar del catálogo (WebP 600×600 sobre blanco) y la deja
 * lista para enviar. Si el navegador no puede procesarla, se envía el
 * original y el servidor la estandariza (siempre que no pase de 2 MB).
 */
async function prepararImagen(original: File, quitarFondo: boolean): Promise<void> {
  procesandoImagen.value = true
  try {
    const { archivo, fondoQuitado: quitado } = await estandarizarImagen(original, { quitarFondo, nombre: original.name })
    selectedFile.value = archivo
    fondoQuitado.value = quitado
    if (quitarFondo && !quitado) {
      errors.value.imagen = 'No se encontró un fondo uniforme que quitar: la foto se deja como está.'
    }
    mostrarVistaPrevia(archivo)
  } catch {
    if (original.size > MAX_TAMANO_IMAGEN_BYTES) {
      errors.value.imagen = 'La imagen no puede superar los 2 MB en este equipo.'
      selectedFile.value = null
      imagenOriginal.value = null
      currentImage.value = props.product?.imagen || ''
      return
    }
    selectedFile.value = original
    fondoQuitado.value = false
    if (quitarFondo) errors.value.imagen = 'Este equipo no puede quitar el fondo de la imagen.'
    mostrarVistaPrevia(original)
  } finally {
    procesandoImagen.value = false
  }
}

/** Valida y deja lista la imagen, venga del selector, de soltarla o de la cámara. */
function aceptarArchivo(file: File | undefined | null): boolean {
  if (!file || props.readonly) return false

  const tipoValido =
    TIPOS_IMAGEN_PERMITIDOS.has(file.type) ||
    (!file.type && EXTENSIONES_PERMITIDAS.test(file.name))
  if (!tipoValido) {
    errors.value.imagen = 'Formato no compatible. Usa JPG, PNG o WebP.'
    return false
  }

  if (file.size > MAX_TAMANO_ORIGINAL_BYTES) {
    errors.value.imagen = 'La imagen no puede superar los 10 MB.'
    return false
  }

  delete errors.value.imagen
  imagenOriginal.value = file
  removingImage.value = false
  imagenEnProceso = prepararImagen(file, false)
  return true
}

function alternarFondo(): void {
  if (!imagenOriginal.value || procesandoImagen.value) return
  delete errors.value.imagen
  imagenEnProceso = prepararImagen(imagenOriginal.value, !fondoQuitado.value)
}

const handleFileChange = (event: Event) => {
  const target = event.target as HTMLInputElement
  if (!aceptarArchivo(target.files?.[0])) target.value = ''
}

const alSoltarImagen = (event: DragEvent) => {
  arrastrandoImagen.value = 0
  aceptarArchivo(event.dataTransfer?.files?.[0])
}

const removeImage = () => {
  selectedFile.value = null
  imagenOriginal.value = null
  fondoQuitado.value = false
  currentImage.value = ''
  removingImage.value = isEditing.value
  delete errors.value.imagen
  if (fileInput.value) {
    fileInput.value.value = ''
  }
}

const onPhotoCaptured = (photoData: string) => {
  // Convertir data URL a File y pasarlo por el mismo camino que un archivo
  fetch(photoData)
    .then(res => res.blob())
    .then(blob => {
      showPhotoCapture.value = false
      aceptarArchivo(new File([blob], 'captured-photo.jpg', { type: blob.type || 'image/jpeg' }))
    })
    .catch(err => {
      console.error('Error converting photo data:', err)
      errors.value.imagen = 'No se pudo procesar la fotografía capturada.'
    })
}

/* El propio PhotoCapture explica el fallo y ofrece elegir un archivo: aquí
   no se repite con un alert(). */
const onPhotoCaptureError = (error: string) => {
  console.warn('Cámara no disponible:', error)
}

const openPhotoCapture = () => {
  showPhotoCapture.value = true
}

const handleSubmit = async () => {
  if (imagenEnProceso) await imagenEnProceso
  const errorImagen = errors.value.imagen
  if (!validateForm()) return
  if (errorImagen && !selectedFile.value) errors.value.imagen = errorImagen

  loading.value = true

  try {
    const formData = new FormData()

    // Agregar campos del formulario
    Object.entries(form.value).forEach(([key, value]) => {
      if ((key === 'categoria_id' || key === 'subcategoria_id') && value === '') {
        return
      }
      /* multipart/form-data solo transporta texto: los booleanos van como
         '1'/'0', que la regla `boolean` de Laravel acepta sin ambigüedad. */
      if (typeof value === 'boolean') {
        formData.append(key, value ? '1' : '0')
      } else if (value !== null && value !== undefined) {
        formData.append(key, value.toString())
      }
    })

    if (!isEditing.value && Number(form.value.stock) > 0) {
      const { codigo, vencimiento, costo } = loteInicial.value
      if (codigo.trim()) formData.append('lote_inicial_codigo', codigo.trim().toUpperCase())
      if (vencimiento) formData.append('lote_inicial_vencimiento', vencimiento)
      if (costo !== '' && costo !== null) formData.append('lote_inicial_costo', String(costo))
    }

    // Agregar imagen o señal de eliminación para PUT multipart en Laravel
    if (selectedFile.value) {
      formData.append('imagen', selectedFile.value)
    } else if (isEditing.value && removingImage.value) {
      formData.append('quitar_imagen', '1')
    }

    // No fijar Content-Type manualmente: Axios añade multipart/form-data con boundary.
    // En edición se usa POST + _method=PUT porque PHP no parsea archivos en PUT directo.
    let response
    if (isEditing.value) {
      formData.append('_method', 'PUT')
      response = await api.post(`/productos/${props.product!.id}`, formData)
    } else {
      response = await api.post('/productos', formData)
    }

    emit('saved', response.data)
    closeModal()
  } catch (error: unknown) {
    console.error('Error saving product:', error)

    const axiosError = error as { response?: { data?: { errors?: Record<string, string | string[]> } } }
    const serverErrors = axiosError.response?.data?.errors
    if (serverErrors) {
      const normalizados: Record<string, string> = {}
      Object.entries(serverErrors).forEach(([campo, mensaje]) => {
        normalizados[campo] = (Array.isArray(mensaje) ? mensaje[0] : mensaje) ?? ''
      })
      /* Un campo sin mensaje propio en el formulario (p. ej. una regla
         nueva del servidor) no puede fallar en silencio. */
      const conMensaje = ['nombre', 'laboratorio', 'presentacion', 'tipo', 'precio', 'codigo_barras', 'stock', 'imagen', 'tipo_afectacion_igv', 'lote_inicial_codigo', 'lote_inicial_vencimiento', 'lote_inicial_costo']
      const sinLugar = Object.entries(normalizados).find(([campo]) => !conMensaje.includes(campo))
      if (sinLugar) normalizados.general = sinLugar[1]
      errors.value = normalizados
    } else {
      errors.value = { general: 'No se pudo guardar el producto. Inténtalo de nuevo.' }
    }
  } finally {
    loading.value = false
  }
}

const closeModal = () => {
  cancelarSugerencia()
  emit('close')
}

watch(() => form.value.categoria_id, (newCategory, oldCategory) => {
  if (hydratingForm.value) return
  if (newCategory !== oldCategory) {
    form.value.subcategoria_id = ''
  }
})

// Watchers
watch(
  () => props.isOpen,
  (newVal) => {
    if (newVal) {
      if (isEditing.value) {
        loadProduct()
      } else {
        resetForm()
      }
    }
  },
  { immediate: true },
)

/* ---- Código de barras: lector USB o cámara ---- */
const escanerAbierto = ref(false)
const codigoRecienLeido = ref(false)

function asignarCodigo(codigo: string): void {
  escanerAbierto.value = false
  form.value.codigo_barras = codigo.trim()
  codigoRecienLeido.value = true
}

/* Un código mal leído (o de otro envase) se corrige en un paso: se borra y se
   abre la cámara de nuevo, sin tener que seleccionar y suprimir el texto. */
function reescanearCodigo(): void {
  form.value.codigo_barras = ''
  codigoRecienLeido.value = false
  escanerAbierto.value = true
}

/* Con el modal abierto, una lectura llena el código (y su Enter no envía el
   formulario a medio llenar). */
useLectorCodigoBarras(asignarCodigo, {
  activo: () => props.isOpen && !props.readonly && !escanerAbierto.value,
})

watch(() => props.isOpen, (abierto) => {
  if (abierto) {
    costoUtilidad.value = ''
    costoDesde.value = ''
    if (props.product?.id && !props.readonly) void cargarCostoReferencia(props.product.id)
  }
  codigoRecienLeido.value = Boolean(abierto && props.codigoInicial)
  if (!abierto) {
    cancelarSugerencia()
    return
  }
  if (!isEditing.value && props.codigoInicial) {
    nextTick(() => {
      form.value.codigo_barras = props.codigoInicial ?? ''
      if (!props.readonly) void sugerirDatos(props.codigoInicial ?? '')
    })
  }
  if (props.fotoInicial && !props.readonly) {
    nextTick(() => aceptarArchivo(props.fotoInicial))
  }
})

/* ---- Sugerencia de nombre y marca para un código nuevo ----
   No bloquea: el formulario se puede llenar mientras tanto, y solo se
   completan los campos que siguen vacíos cuando llega la respuesta. */
const sugerencia = ref<{
  estado: 'inactiva' | 'buscando' | 'aplicada' | 'sin-datos'
  codigo: string
  fuente?: string
}>({ estado: 'inactiva', codigo: '' })
let controladorSugerencia: AbortController | null = null

function cancelarSugerencia(): void {
  controladorSugerencia?.abort()
  controladorSugerencia = null
  sugerencia.value = { estado: 'inactiva', codigo: '' }
}

async function sugerirDatos(codigo: string): Promise<void> {
  cancelarSugerencia()
  const limpio = codigo.trim()
  if (!/^\d{8,14}$/.test(limpio)) return

  const controlador = new AbortController()
  controladorSugerencia = controlador
  sugerencia.value = { estado: 'buscando', codigo: limpio }

  let datos: SugerenciaCodigo | null = null
  try {
    datos = await buscarSugerenciaCodigo(limpio, controlador.signal)
  } catch {
    datos = null
  }
  if (controlador.signal.aborted || !props.isOpen) return
  controladorSugerencia = null

  if (!datos?.encontrado) {
    sugerencia.value = { estado: 'sin-datos', codigo: limpio }
    return
  }

  let aplicada = false
  if (datos.nombre && !form.value.nombre.trim()) {
    form.value.nombre = datos.nombre
    aplicada = true
  }
  if (datos.marca && !form.value.laboratorio.trim()) {
    form.value.laboratorio = datos.marca
    aplicada = true
  }
  sugerencia.value = aplicada
    ? { estado: 'aplicada', codigo: limpio, fuente: datos.fuente }
    : { estado: 'inactiva', codigo: '' }
}

const FUENTES: Record<string, string> = {
  open_food_facts: 'Open Food Facts',
  open_beauty_facts: 'Open Beauty Facts',
  open_products_facts: 'Open Products Facts',
  upcitemdb: 'UPCitemdb',
}
const nombreFuente = (fuente?: string) => (fuente && FUENTES[fuente]) || 'una base pública'

watch(() => props.product, () => {
  if (props.isOpen && isEditing.value) {
    loadProduct()
  }
})
</script>