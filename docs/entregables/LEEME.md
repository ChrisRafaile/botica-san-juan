# Entregables

| Archivo | En el repositorio | Qué es |
|---|---|---|
| `INFORME-FINAL-S18.md` | Sí | Fuente de los puntos 28 a 34 (capítulo XXVI del informe final). |
| `PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.docx` | No (`.gitignore`) | Informe final del Proyecto Final, Semana 18. |
| `PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.pdf` | No (`.gitignore`) | El mismo informe exportado por Word. |
| `SPEECH-SUSTENTACION-S18.md` | Sí | Fuente del guion de sustentación (capítulo XXVI a Anexos), con marcadores de página y figura. |
| `SPEECH-SUSTENTACION-S18-Botica-San-Juan-ChristopherRafaile.docx` / `.pdf` | No (`.gitignore`) | Guion de sustentación (5–7 min) con páginas y figuras reales del informe. |

El `.docx` y el `.pdf` no se publican: contienen fotografías del negocio y datos de
la operación. Se generan en local con los scripts de `docs/scripts/`.

## Estado al cierre (30-11-2026)

- 91 páginas (tope ampliado por la docente a 96), sin páginas en blanco. Respecto al 28-11 se añadieron
  cuatro evidencias al capítulo XXVI: tablero en vista de lista, Better Stack por fases, PostHog
  anónimo y mosaico 2×2 de Gmail (`S18-06` a `S18-09`); y para las verificaciones finales: tres
  incidentes cerrados en GitHub (#83–#85), respaldo diario automático (`S18-11`, `S18-12`),
  prueba de caída del monitor local (`S18-15`), conmutación offline (`DG-05`, `S18-13`) y
  configuración de Better Stack (`S18-14`).
- Índices general, de figuras y de tablas actualizados con sus páginas reales; el
  documento se abre sin el aviso de actualizar campos.
- La verificación automática pasa: sin marcadores rotos ni huecos de captura, sin RUC,
  AnyDesk, credenciales ni correos personales.

## Cómo se regenera

```powershell
python -X utf8 docs/scripts/ensamblar-informe-final-s18.py --desde <base.docx>
python -X utf8 docs/scripts/cerrar-indices-y-verificar-s18.py
```

- **`<base.docx>`** es la copia fija del informe anterior al cierre. Partir siempre de
  ella hace que el ensamblado se pueda repetir: cada pasada parte del mismo documento y
  no vuelve a recortar lo ya recortado. Como contiene los mismos datos que el `.docx`,
  tampoco está en el repositorio.
- **`docs/scripts/datos-s18/sintesis.json`** son los recortes del contenido heredado,
  ordenados por prioridad. Su campo `aplicar` es el corte medido: con 21 operaciones salen
  91 páginas.
- **`docs/scripts/datos-s18/coherencia.json`** son las correcciones de estado temporal y
  de citas.
- **El segundo script necesita Word instalado (COM).** Actualiza los índices, exporta el
  PDF y falla si algo no cumple.
- **Speech de sustentación**, después de los dos pasos anteriores:
  `python -X utf8 docs/scripts/generar-speech-s18.py`. Lee el PDF y el `.docx` finales,
  sustituye `{{PAG:apartado}}`, `{{FIG:archivo.png}}` y `{{PAGFIG:archivo.png}}` por la página
  impresa y el número de figura reales, y falla si queda un marcador sin resolver o si la
  duración calculada (135 palabras/min) sale de 5–7 minutos. Hay que regenerarlo cada vez que
  cambie la paginación del informe.
