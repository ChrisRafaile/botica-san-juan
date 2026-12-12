# Avisos de Yape y Plin en el POS con MacroDroid

El celular de la botica reenvía cada notificación de pago de Yape o Plin a la
API (`POST /api/webhooks/pagos-moviles`). El POS la muestra en un aviso discreto
y permite vincularla a la venta al cobrar, con remitente y código de seguridad.

> **Regla de operación:** el aviso es una ayuda, nunca un requisito. Si el
> celular se queda sin batería o sin datos, se cobra igual que siempre.

## Antes de empezar (una sola vez, en el servidor)

1. Genera un token largo y aleatorio en tu computadora:

   ```bash
   openssl rand -hex 32
   ```

2. En Render → servicio de la API → **Environment**, crea la variable
   `PAGOS_MOVILES_WEBHOOK_SECRET` con ese valor y guarda (Render redespliega).
   Sin esta variable el webhook rechaza todo con `401`.
3. Ese mismo valor es el que irá en MacroDroid como `X-Webhook-Token`.
   No lo pegues en chats, capturas ni en el repositorio.

> Esta función solo existe en producción después de unir la rama
> `feat/yape-plin-y-sentry` y desplegar, porque crea la tabla
> `notificaciones_pago_movil` (la migración corre en el despliegue).

## En el celular Android

### 1. Instalar y dar permisos

1. Instala **MacroDroid** desde Google Play.
2. Abre MacroDroid y concede **Acceso a notificaciones** cuando lo pida
   (Ajustes de Android → Notificaciones → Acceso a notificaciones → MacroDroid).
3. Quita MacroDroid de la **optimización de batería** (Ajustes → Aplicaciones →
   MacroDroid → Batería → Sin restricciones). Si no, Android puede dormirlo.
4. En Yape y en la app del banco con Plin, deja **activadas** sus notificaciones.
5. En Android 15 o superior, si los avisos no disparan la macro, desactiva
   «Notificaciones mejoradas» en los ajustes de notificaciones del celular.

### 2. Crear la macro

**Agregar macro** → nombre: `Botica – pagos Yape/Plin`.

**Disparador (Trigger)**

- Notificación → **Notificación recibida**.
- Seleccionar aplicaciones → **Incluir**:
  - **Yape** (`com.bcp.innovacxion.yapeapp`).
  - La app del banco donde recibe **Plin** (Interbank, BBVA, Scotiabank, etc.).
- Contenido del texto: **Cualquier texto** (el servidor filtra; los pagos
  enviados y las promociones se ignoran).
- Marca **Ignorar notificaciones persistentes** y **Evitar disparos múltiples**.

**Acción 1 · Variables → Fijar variable**

- Variable **local** de tipo **Diccionario**, nombre `payload`, con estas claves
  (usa el botón **…** para insertar cada texto mágico):

  | Clave         | Valor                |
  |---------------|----------------------|
  | `app`         | `{not_app_package}`  |
  | `titulo`      | `{not_title}`        |
  | `texto`       | `{notification}`     |
  | `texto_largo` | `{not_text_big}`     |
  | `recibido_en` | `{not_timestamp}`    |

**Acción 2 · Interacciones web → Solicitud HTTP**

- Método: **POST**
- URL: `https://botica-san-juan-api.onrender.com/api/webhooks/pagos-moviles`
- Tiempo de espera: **90 s** (el plan gratuito de Render tarda en despertar).
- **Permitir cualquier certificado: apagado.**
- Header Params:
  - `X-Webhook-Token` = `TU_TOKEN_AQUÍ` (el valor de `PAGOS_MOVILES_WEBHOOK_SECRET`)
  - `Accept` = `application/json`
- Content Body: tipo `application/json`, texto: `{lvjson=payload}`
- Opcional: «Guardar código HTTP en variable entera» → `http_code`, para ver el
  resultado en el registro de MacroDroid.

> Usa siempre `{lvjson=payload}`. Así MacroDroid escapa comillas y saltos de
> línea. No escribas el JSON a mano con textos mágicos entre comillas.

El cuerpo que llega a la API tiene esta forma:

```json
{
  "app": "com.bcp.innovacxion.yapeapp",
  "titulo": "Confirmación de Pago",
  "texto": "Yape! JUAN PEREZ te envió un pago por S/ 0.10. El cód. de seguridad es: 427",
  "texto_largo": "Yape! JUAN PEREZ te envió un pago por S/ 0.10. El cód. de seguridad es: 427",
  "recibido_en": "1797091200000"
}
```

### 3. Probar con S/ 0.10

1. Abre el POS en la computadora (pantalla de **Punto de venta**).
2. Desde otro celular, envía **S/ 0.10** por Yape al número de la botica.
3. En el celular de la botica, MacroDroid → **Registro del sistema**: debe
   aparecer la solicitud HTTP con código **201** (pago guardado).
   - `200` con `"guardado": false`: llegó, pero no se reconoció como pago
     recibido (revisa que sea un pago entrante y no un aviso de la app).
   - `200` con `"duplicado": true`: ese aviso ya se había guardado.
   - `401`: el token no coincide o falta la variable en Render.
   - `429`: demasiadas solicitudes en un minuto; espera y reintenta.
4. En menos de 10 segundos, el POS muestra el aviso abajo a la derecha:
   «Yape · S/ 0.10», el remitente, el código de 3 dígitos y hace cuánto llegó.
5. Agrega un producto de S/ 0.10 (o cualquier venta de ese total): el aviso dice
   **Coincide con el total**. Pulsa **Usar al cobrar** y luego **Enter**.
6. Repite con Plin desde la app del banco.
7. Si el pago de prueba no corresponde a una venta, pulsa **No es de una venta**
   y desaparece de la lista.

## Cómo se usa en la caja

- El aviso sale solo cuando llega un pago; se puede cerrar con la ✕.
- Al cobrar con Yape o Plin, el panel muestra los pagos de los últimos 15
  minutos. Si uno coincide con el total, ya viene marcado: **Enter** cobra y
  lo vincula. Pulsarlo otra vez lo desmarca.
- Si no llegó ningún aviso, se cobra igual. Nada se bloquea.
- Un pago ya vinculado a otra venta no se vuelve a vincular.

## Problemas comunes

| Síntoma | Qué revisar |
|---|---|
| No aparece nada en el registro de MacroDroid | Acceso a notificaciones, batería sin restricciones y que la app esté incluida en el disparador. |
| Código `401` | Token distinto al de Render o variable no creada. |
| Llega `201` pero el POS no muestra nada | Que el POS esté abierto y la pestaña visible; el aviso solo se ofrece 15 minutos. |
| Remitente o monto vacío/raro | El formato del aviso cambió. El texto original queda en la tabla `notificaciones_pago_movil` (columna `texto_crudo`) para ajustar el lector. |
