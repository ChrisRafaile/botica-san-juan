"""Fase 1: auditoría de productos sin fotografía (solo lectura).

Uso:
    NEON_DATABASE_URL=... python -I scripts/imagenes/auditoria.py

Escribe en storage/reportes_fotografias/ (excluido de Git):
    pendientes_fotos.csv, top150_fotos.csv, resumen_laboratorios.csv, resumen_sin_codigo.csv
"""
from __future__ import annotations

import csv
import sys
from collections import Counter, defaultdict
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
for _flujo in (sys.stdout, sys.stderr):  # la consola de Windows no es UTF-8 y -I ignora PYTHONIOENCODING
    _flujo.reconfigure(encoding="utf-8", errors="replace")

import config  # noqa: E402
import validator  # noqa: E402

CAMPOS = ["id", "codigo_barras", "nombre", "concentracion", "presentacion", "laboratorio", "stock_actual"]

# No hay columna «activo»: un producto cuenta si tiene precio de venta y stock.
CONSULTA = """
SELECT id, coalesce(trim(codigo_barras), '') AS codigo_barras, nombre,
       coalesce(concentracion, '') AS concentracion, coalesce(presentacion, '') AS presentacion,
       coalesce(nullif(trim(laboratorio), ''), '(sin laboratorio)') AS laboratorio, stock AS stock_actual
FROM productos
WHERE stock > 0
  AND (imagen IS NULL OR trim(imagen) = '' OR lower(trim(imagen)) = %s)
ORDER BY stock DESC, id
"""


def escribir(ruta: Path, campos: list[str], filas: list[dict]) -> None:
    # utf-8-sig para que Excel abra bien las tildes.
    with ruta.open("w", newline="", encoding="utf-8-sig") as f:
        w = csv.DictWriter(f, fieldnames=campos, extrasaction="ignore")
        w.writeheader()
        w.writerows(filas)


def main() -> None:
    config.REPORTES.mkdir(parents=True, exist_ok=True)
    with config.conectar(solo_lectura=True) as cx, cx.cursor() as cur:
        cur.execute(CONSULTA, (config.IMAGEN_RESPALDO,))
        nombres = [d[0] for d in cur.description]
        filas = [dict(zip(nombres, r)) for r in cur.fetchall()]

    repeticiones = Counter(f["codigo_barras"] for f in filas if f["codigo_barras"])
    for f in filas:
        f["tipo_codigo"] = validator.clasificar(f["codigo_barras"])
        f["ean_duplicado"] = "si" if f["codigo_barras"] and repeticiones[f["codigo_barras"]] > 1 else ""

    extendidos = CAMPOS + ["tipo_codigo", "ean_duplicado"]
    escribir(config.REPORTES / "pendientes_fotos.csv", extendidos, filas)
    escribir(config.REPORTES / "top150_fotos.csv", extendidos, filas[:150])

    sin_codigo = [f for f in filas if f["tipo_codigo"] not in ("ean13", "ean8")]
    escribir(config.REPORTES / "resumen_sin_codigo.csv", CAMPOS + ["tipo_codigo"], sin_codigo)

    labs: dict[str, dict] = defaultdict(lambda: {"productos": 0, "unidades": 0, "con_ean_valido": 0})
    for f in filas:
        d = labs[f["laboratorio"]]
        d["productos"] += 1
        d["unidades"] += int(f["stock_actual"])
        d["con_ean_valido"] += f["tipo_codigo"] in ("ean13", "ean8")
    resumen = [{"laboratorio": k, **v} for k, v in sorted(labs.items(), key=lambda kv: (-kv[1]["productos"], kv[0]))]
    escribir(config.REPORTES / "resumen_laboratorios.csv", ["laboratorio", "productos", "unidades", "con_ean_valido"], resumen)

    tipos = Counter(f["tipo_codigo"] for f in filas)
    print(f"Pendientes con stock: {len(filas)} productos, {sum(int(f['stock_actual']) for f in filas)} unidades")
    print("Códigos:", dict(tipos))
    print("EAN repetidos entre productos:", sum(1 for f in filas if f["ean_duplicado"]))
    print("Laboratorios:", len(resumen), "| top 5:", [(r["laboratorio"], r["productos"]) for r in resumen[:5]])


if __name__ == "__main__":
    main()
