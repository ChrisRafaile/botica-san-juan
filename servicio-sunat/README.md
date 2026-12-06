# servicio-sunat — microservicio OSE-Greenter

Genera el **UBL 2.1**, **firma** con el certificado del emisor, **envía** a la
SUNAT por SOAP y devuelve el **CDR**. El backend (`botica-san-juan-backend`) no
habla SOAP ni toca el certificado: le manda JSON a este servicio por REST
(`App\Services\SunatClient`), y este hace el resto.

```
backend  --(JSON, Bearer token)-->  servicio-sunat  --(SOAP, firma)-->  SUNAT e-beta
                                           |
                                      certificado .p12
```

Por qué separado: quien firma custodia el certificado y la clave SOL. Aislarlo
del backend limita el daño de una fuga y deja una sola pieza responsable de
sumar los importes y declararlos.

## Requisitos

- PHP ≥ 8.1 con **ext-soap**, ext-openssl y ext-zip.
  - `ext-soap` NO suele venir activada. En `C:\php\php.ini` quita el `;` de
    `;extension=soap` (el `php_soap.dll` ya está en `C:\php\ext`). Comprueba con
    `php -m | findstr soap`.
- Composer.

## Instalación

```bash
cd servicio-sunat
composer install
cp .env.example .env     # y completa .env
```

## Probar sin SUNAT (offline)

Verifica lo difícil —construir el UBL y firmarlo— sin red, con el certificado
de prueba:

```bash
composer smoke
```

Debe terminar en `RESULTADO: OK`. Deja el XML firmado en
`storage/smoke-firmado.xml` para inspección.

## Levantar el servicio

```bash
composer serve        # php -S 127.0.0.1:8081 -t public
```

Rutas:

| Método | Ruta            | Auth            | Qué hace                                  |
|--------|-----------------|-----------------|-------------------------------------------|
| GET    | `/salud`        | —               | Chequeo de vida: `{ok:true, ambiente}`    |
| POST   | `/comprobantes` | `Bearer` token  | Firma y envía; devuelve el CDR            |

## Contrato de `POST /comprobantes`

```jsonc
{
  "tipo_comprobante": "boleta",        // boleta | factura
  "serie": "B001",                      // F* para factura, B* para boleta
  "numero": 123,
  "fecha_emision": "2026-12-02T10:30:00",
  "moneda": "PEN",
  "cliente": { "tipo_doc": "1", "num_doc": "44556677", "nombre": "JUAN PEREZ" },
  "lineas": [
    { "codigo": "001", "descripcion": "PARACETAMOL 500MG", "cantidad": 2, "valor_unitario": 50.0, "afectacion": "10" },
    { "codigo": "002", "descripcion": "INSULINA NPH",       "cantidad": 1, "valor_unitario": 80.0, "afectacion": "20" }
  ]
}
```

- `afectacion` es el catálogo 07 de la SUNAT: **10** gravado, **20** exonerado,
  **30** inafecto. En el sistema es `producto.tipo_afectacion_igv`.
- Los totales (bases, IGV, total) **los calcula el microservicio** a partir de
  las líneas. El backend dice qué se vende; el firmante dice cuánto suma.
- `valor_unitario` es **sin IGV**. Para líneas gravadas el IGV (18 %) se añade
  **por diferencia**: `round(cantidad × valor × 1.18, 2) − base`. Así el total
  declarado es siempre lo cobrado. Calcularlo como `base_redondeada × 18 %`
  descuadraba un céntimo (S/ 6.00 → IGV 0.91, total 5.99): así salió la B001-12.
- `cliente_tipo_doc` (opcional) es el catálogo 06. Una **boleta sin número de
  documento** se declara siempre como `0` (clientes varios), nunca como DNI
  `00000000`. Una factura es siempre `6` y exige RUC: sin él responde 422.

Respuesta (mismo contrato que espera `SunatClient`):

```jsonc
{
  "ok": true,
  "status": "aceptada",               // aceptada | observada | rechazada | pendiente
  "code": "0",
  "message": "La Boleta ... ha sido aceptada",
  "ticket": null,
  "response": {
    "cdr_base64": "UEsDBB...",
    "notas": [],
    "xml_firmado_base64": "PD94bWwg...",  // el UBL exacto que salió hacia la SUNAT
    "xml_firmado_sha256": "9f2c…"          // SHA-256 de esos mismos bytes
  }
}
```

El XML firmado se devuelve siempre que exista, también en un rechazo. Este
servicio **no lo guarda**: su disco en Render se borra en cada despliegue. Lo
guarda el backend, en la base (`comprobantes_electronicos.xml_firmado`).

`pendiente` = no se pudo llegar a la SUNAT (se reintenta). `rechazada` = la
SUNAT rechazó el comprobante (se corrige). No son lo mismo.

## Conectar el backend (modo B)

En el `.env` del backend:

```
SUNAT_MODE=beta
SUNAT_BASE_URL=http://127.0.0.1:8081      # HTTP solo se admite contra localhost en beta
SUNAT_TOKEN=<el mismo SERVICE_TOKEN de aquí>
```

`SunatClient` añadirá la cabecera `X-Sunat-Entorno: beta` y llamará a
`SUNAT_BASE_URL/comprobantes`.

> **Pendiente de integración:** hoy el backend arma un payload sin líneas
> (`App\Jobs\EnviarComprobanteASunat` / `FacturacionController`). Para un
> comprobante real debe enviar `lineas[]` tomadas de `comprobante->pedido`, con
> la `afectacion` de cada `producto`. Mientras tanto, el microservicio degrada a
> una sola línea gravada a partir de `total`, suficiente para validar el
> empaquetado y la firma contra beta, pero no para un comprobante real.

## El RUC del emisor

El backend envía en cada payload un bloque `emisor` con el RUC, la razón social,
el nombre comercial y la dirección que el dueño guarda en Configuración: los
mismos que imprimen el PDF, el QR y el ticket. `App\Emisor` decide qué se firma:

- Lo que trae `emisor` gana; lo que falte sale de `COMPANY_*` (un backend que no
  manda `emisor` sigue funcionando como antes).
- **Beta**: el usuario de homologación `MODDATOS` vale para cualquier RUC, así
  que se firma con el RUC del payload (p. ej. `10075148297`, persona natural).
- **Producción**: el usuario SOL pertenece a `COMPANY_RUC`. Si el payload trae
  otro RUC, no se firma: responde 500 con `status: pendiente` (`EmisorIncoherente`)
  y el backend reintenta cuando las variables estén al día.
- El usuario del sobre SOAP se arma con el RUC del documento ya construido, así
  que el RUC del XML y el del usuario SOL nunca difieren.

Para pasar a producción con el RUC real (persona natural) hay que actualizar en
el servicio de Render del firmante: `COMPANY_RUC=10075148297`,
`COMPANY_RAZON_SOCIAL=RAFAILE ORUE RUTHERFORD LINCOLN`,
`COMPANY_NOMBRE_COMERCIAL=BOTICAS SAN JUAN`, `COMPANY_DIRECCION` (la del
domicilio fiscal), `SUNAT_SOL_USUARIO` / `SUNAT_SOL_CLAVE` (usuario secundario
de ese RUC) y el certificado digital del mismo RUC (`SUNAT_CERT_BASE64` /
`SUNAT_CERT_CLAVE`).

## Credenciales de prueba (beta)

La SUNAT publica un emisor de homologación: **RUC `20000000001`**, usuario
**`MODDATOS`**, clave **`moddatos`**. El certificado puede ser el autofirmado de
prueba: beta valida la estructura de la firma, no la cadena de confianza. Para
**producción** hacen falta el certificado tributario real y su clave.
