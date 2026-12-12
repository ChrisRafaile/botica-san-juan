/**
 * Contrato de la capa de persistencia local del punto de venta.
 * ---------------------------------------------------------------------------
 * POR QUÉ HAY UNA INTERFAZ Y NO SE LLAMA A IndexedDB DIRECTAMENTE
 *
 * La aplicación va a empaquetarse con Tauri y entonces la cola de ventas
 * vivirá en SQLite, no en IndexedDB. Si la lógica de negocio hablara con
 * IndexedDB a pelo, ese cambio obligaría a tocar el store, la vista de caja y
 * las pruebas. Con esta interfaz solo se escribe un driver nuevo.
 *
 * No es una abstracción preventiva por si acaso: el segundo driver está
 * decidido y planificado. Esa es la diferencia entre una interfaz útil y una
 * capa de indirección que nadie va a usar nunca.
 *
 * La interfaz es deliberadamente pequeña —ocho métodos— y está escrita en
 * términos del dominio (ventas pendientes, eventos), no del almacenamiento
 * (transacciones, cursores, object stores). Un driver de SQLite no debería
 * tener que fingir que tiene cursores.
 */

/** Estado de una venta dentro de la cola local. */
export type EstadoLocal = 'pendiente' | 'sincronizada' | 'rechazada'

export type NivelEvento = 'info' | 'warning' | 'error'

export interface LineaVentaLocal {
  producto_id: number
  unidad_venta: 'unidad' | 'blister' | 'caja'
  cantidad: number
  /* Se guardan nombre y precio del momento de la venta porque el ticket de
     contingencia hay que poder reimprimirlo sin conexión, y el catálogo local
     podría haberse actualizado desde entonces. El servidor no los usa: vuelve
     a calcular el precio con su propia tabla. */
  nombre: string
  precio_unitario: number
  /** El vendedor cambió el P.U. en la caja: solo entonces el servidor usa
      `precio_unitario` en vez de su propia tabla. */
  precio_editado?: boolean
}

export interface PagoLocal {
  medio: string
  monto?: number
  monto_recibido?: number
  referencia?: string
  /** Aviso real de Yape/Plin elegido en la caja (notificaciones_pago_movil). */
  notificacion_id?: number
}

/** La nota de venta es interna: se numera e imprime, pero no va a la SUNAT. */
export type TipoComprobante = 'boleta' | 'factura' | 'nota_venta'

/** Comprobante emitido por el servidor al cobrar en línea. */
export interface ComprobanteEmitido {
  id: number
  tipo: TipoComprobante
  serie: string
  /** Correlativo completo: B001-00000014. */
  numero: string
  estado_sunat: 'pendiente' | 'aceptada' | 'observada' | 'rechazada'
  codigo_sunat?: string | null
  mensaje_sunat?: string | null
  total: number
}

/** Nota de venta numerada por el servidor (NV01-0000001). */
export interface NotaVentaEmitida {
  tipo: 'nota_venta'
  serie: string
  numero: string
  identificador: string
  total: number
}

export interface VentaLocal {
  /** UUID v4 generado en la caja. Clave de idempotencia de todo el sistema. */
  uuid_local: string
  /** Ticket interno entregado al cliente (NV-000127). No es comprobante de pago. */
  nota_contingencia: string
  /** Momento del cobro en el mostrador, en ISO 8601 con zona horaria. */
  registrada_en: string
  cliente: {
    nombre?: string | null
    documento?: string | null
    tipo_documento?: 'dni' | 'ruc' | 'ce' | 'sin_documento'
  }
  observacion?: string | null
  /** Lo que eligió el vendedor. Sin red no se valida en el servidor: si no es
   *  emitible, al sincronizar se aplica la regla del documento. */
  tipo_comprobante?: TipoComprobante
  items: LineaVentaLocal[]
  pagos: PagoLocal[]
  total: number

  estado: EstadoLocal
  /** Cuántas veces se intentó enviar. Sirve para no reintentar en bucle eterno. */
  intentos: number
  /** Motivo devuelto por el servidor cuando el estado es `rechazada`. */
  motivo?: string | null
  /** Correlativo oficial, una vez sincronizada. */
  comprobante?: string | null
  pedido_id?: number | null
}

export interface EventoLocal {
  id?: number
  nivel: NivelEvento
  codigo: string
  mensaje: string
  creado_en: string
  uuid_local?: string | null
  contexto?: Record<string, unknown> | null
}

/**
 * Producto del catálogo maestro guardado en la caja.
 *
 * Lleva lo necesario para BUSCAR y PONER PRECIO sin red, y nada más. En
 * particular **no lleva stock**: cambia con cada venta de cualquier caja, y
 * una cifra de esta mañana invita a prometer lo que ya no hay. Sin conexión
 * la pantalla dice «sin verificar» en lugar de inventar un número.
 */
export interface ProductoLocal {
  id: number
  nombre: string
  concentracion?: string | null
  presentacion?: string | null
  laboratorio?: string | null
  principio_activo?: string | null
  codigo_barras?: string | null
  requiere_receta: boolean
  afecto_igv: boolean
  tipo_afectacion_igv: '10' | '20' | '30'
  afectacion: string
  precio: number
  precio_blister?: number | null
  precio_caja?: number | null
  unidades_por_blister?: number | null
  blisters_por_caja?: number | null
  venta_fraccionada: boolean
  /** Foto del producto (URL de R2 o ruta de /storage); null si no tiene. */
  imagen?: string | null
  /** Indicaciones o dosis rápida (desde el formato 3 del catálogo). */
  indicaciones?: string | null
  actualizado_en: string
}

/**
 * Lo que la caja necesita de su almacén, sin saber cuál es.
 *
 * Todos los métodos son asíncronos aunque un driver en memoria podría
 * resolverlos al instante: IndexedDB y SQLite no pueden, y una interfaz que
 * los obligue a fingir que sí acabaría con `await` colados a medias por todo
 * el código de llamada.
 */
export interface AlmacenLocal {
  /** Nombre del driver, para la bitácora y el panel de diagnóstico. */
  readonly nombre: string

  abrir(): Promise<void>

  // --- cola de ventas ---
  guardarVenta(venta: VentaLocal): Promise<void>
  ventasPendientes(limite?: number): Promise<VentaLocal[]>
  marcarVenta(uuid: string, cambios: Partial<VentaLocal>): Promise<void>
  /** La venta más antigua sin sincronizar, para medir el atraso frente a SUNAT. */
  pendienteMasAntigua(): Promise<VentaLocal | null>

  // --- bitácora ---
  registrarEvento(evento: EventoLocal): Promise<void>
  eventos(limite?: number): Promise<EventoLocal[]>

  // --- catálogo maestro ---
  guardarCatalogo(productos: ProductoLocal[]): Promise<void>
  buscarEnCatalogo(termino: string, limite?: number): Promise<ProductoLocal[]>
}
