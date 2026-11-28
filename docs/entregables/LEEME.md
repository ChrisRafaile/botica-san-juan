# Entregables

| Archivo | En el repositorio | Qué es |
|---|---|---|
| `INFORME-FINAL-S18.md` | Sí | Fuente de los puntos 28 a 34 (capítulo XXVI del informe final). |
| `PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.docx` | No (`.gitignore`) | Informe final del Proyecto Final, Semana 18. |
| `PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.pdf` | No (`.gitignore`) | El mismo informe exportado por Word. |

El `.docx` y el `.pdf` no se publican: contienen fotografías del negocio y datos de
la operación. Se generan en local con los scripts de `docs/scripts/`.

## Estado al cierre (28-11-2026)

- 83 páginas (el rango de la guía es 80–90), sin páginas en blanco.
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
  83 páginas.
- **`docs/scripts/datos-s18/coherencia.json`** son las correcciones de estado temporal y
  de citas.
- **El segundo script necesita Word instalado (COM).** Actualiza los índices, exporta el
  PDF y falla si algo no cumple.
