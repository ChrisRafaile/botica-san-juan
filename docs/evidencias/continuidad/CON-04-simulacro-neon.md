# CON-04 · Simulacro de restauración en Neon PostgreSQL (nube)

Fecha: 28 de noviembre de 2026, 23:04–23:06 UTC. Proyecto Neon `botica-san-juan`
(PostgreSQL 16, región aws-us-west-2), rama de producción `production`.

Complementa a CON-01 y CON-03, que midieron la restauración con `pg_dump`/`pg_restore`
sobre PostgreSQL 16 **local**. Aquí se mide el mecanismo del proveedor en la nube: la
restauración a un punto en el tiempo (PITR) sobre el historial de la rama. El
proyecto conserva **6 horas** de historial (`history_retention_seconds = 21600`): es
la ventana en la que esta vía puede recuperar datos. Más allá de 6 horas sigue
haciendo falta el respaldo con `infra/backup/` (regla 3-2-1).

## Garantías del procedimiento

- **Producción no se toca.** Todo ocurre en una rama copia de `production`, creada
  al principio. Sobre `production` solo se ejecutó una consulta de lectura al final.
- **El daño es real, no simulado en papel.** `TRUNCATE TABLE lotes, productos CASCADE`
  vacía el catálogo de la rama temporal.
- **La verificación compara contenido, no solo filas.** La huella MD5 de cada tabla
  (todas sus columnas, en orden de `id`) se toma antes del daño y después de restaurar.
- **Al terminar no queda nada.** Las dos ramas temporales se eliminan.

## Pasos y resultados

| Hora (UTC) | Paso | Resultado |
|---|---|---|
| 23:04:58 | Crear la rama `simulacro-drp-20261128` desde `production` | Rama `br-royal-bread-aryulixi`, LSN 0/8AF1BB0 |
| 23:05:16 | Línea base en la rama | 884 productos, 886 lotes, 4 509 unidades, 62 migraciones |
| 23:05:47.054 | Punto de restauración (catálogo intacto) | — |
| 23:05:48 | Daño: `TRUNCATE TABLE lotes, productos CASCADE` | — |
| 23:05:49.430 | Detección | 0 productos, 0 lotes |
| 23:05:56.987 | Restauración solicitada: rama nueva desde la temporal con `parent_timestamp` = punto de restauración | Rama `br-late-frost-ar3v1aw7`; Neon fija el punto en 23:05:44 |
| 23:06:08.830 | Verificación en la rama restaurada | 884 / 886 / 4 509 / 62 y huellas MD5 idénticas |
| 23:06:22.542 | Comprobación de `production` (lectura) | 884 / 886 y huella idéntica |
| 23:06:23–27 | Eliminar las ramas restaurada y temporal | Solo queda `production` |

Huellas MD5 (antes del daño = después de restaurar):

- `productos`: `786f60e5a42776d9678d75dba5b7d620`
- `lotes`: `0239327028174b86bca375ba39f2687e`

## Medidas

| Medida | Valor | Compromiso |
|---|---|---|
| RTO, desde la detección hasta los datos verificados | **19,4 s** | ≤ 60 min (3 600 s) |
| Tiempo técnico de restauración, desde la solicitud hasta la verificación | 11,8 s | — |
| RPO del simulacro | 0 filas perdidas (no hubo escrituras entre el punto de restauración y el daño) | ≤ 24 h |
| Ventana de recuperación por PITR | 6 h de historial | — |

**Límites.** La base de producción tiene solo el catálogo (unos 16 MB), así que el
RTO crecerá con el tamaño real. El paso que en un incidente real sigue a este, apuntar
la API a la rama restaurada (o finalizar la restauración sobre `production`), no se
ejecutó, porque habría tocado producción. Su coste es un cambio de cadena de conexión
en Render y un redespliegue, unos minutos según el indicador M6.

## Cómo reproducirlo

Con la API de Neon o el MCP de Neon, sustituyendo los identificadores:

1. `POST /projects/{proyecto}/branches` con `{"branch": {"parent_id": "<production>", "name": "simulacro-drp-AAAAMMDD"}}`.
2. En la rama nueva: `select count(*) …` y `select md5(string_agg(p::text, '|' order by p.id)) from productos p` (lo mismo para `lotes`); anotar `clock_timestamp()` como punto de restauración.
3. Daño: `truncate table lotes, productos cascade`.
4. `POST /projects/{proyecto}/branches` con `{"branch": {"parent_id": "<rama temporal>", "parent_timestamp": "<punto>"}, "endpoints": [{"type": "read_write"}]}`.
5. Repetir las consultas del paso 2 en la rama restaurada y comparar.
6. `DELETE /projects/{proyecto}/branches/{id}`: primero la restaurada, luego la temporal.

No se guarda ninguna cadena de conexión ni contraseña en este archivo.

Figura: `CON-04-simulacro-neon.png`, compuesta con
`python docs/scripts/render_terminal.py docs/evidencias/continuidad/CON-04-simulacro-neon.json docs/evidencias/informe-final/CON-04-simulacro-neon.png`
a partir de las salidas literales de cada paso.
