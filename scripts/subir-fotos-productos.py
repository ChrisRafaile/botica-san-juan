"""Sube las fotos de productos de una carpeta local a R2 y las enlaza en Neon.

    # 1) Simulación (por defecto): solo lectura en Neon, no toca R2 ni mueve archivos.
    python -I scripts/subir-fotos-productos.py --carpeta "C:/Users/.../Imagenes-BoticaSanJuan"

    # 2) Corregir el emparejamiento: editar la columna producto_ids del CSV que deja
    #    la simulación (varios ids separados por coma = misma foto para varias tallas)
    #    y volver a simular con él.
    python -I scripts/subir-fotos-productos.py --carpeta ... --asignaciones storage/reportes_fotografias/emparejamiento-fotos.csv

    # 3) Real: sube a R2, actualiza productos.imagen y mueve lo subido a <carpeta>/Subidas/.
    python -I scripts/subir-fotos-productos.py --carpeta ... --asignaciones RUTA.csv --ejecutar --confirmar-produccion

Reglas:
- Cada imagen se convierte a WebP 600x600, centrada sobre blanco sin recortar (calidad 85;
  solo baja si el archivo pasa de 80 KB, igual que el estandarizador del backend).
- En real solo se suben las filas del CSV que quedan «asignada»: las exactas del CSV y las
  probables o dudas con «si» en la columna confirmar. Los archivos que no estaban en el CSV
  esperan a la siguiente simulación.
- Nunca pisa una foto existente salvo con --reemplazar. La clave en R2 lleva un hash del
  contenido, así una foto nueva nunca choca con la caché inmutable de la anterior.

Variables: NEON_DATABASE_URL (host directo, sin -pooler) y, para --ejecutar, R2_*.
"""
from __future__ import annotations

import argparse
import csv
import difflib
import hashlib
import io
import re
import shutil
import sys
import unicodedata
from dataclasses import dataclass, field
from pathlib import Path

DIR_IMAGENES = Path(__file__).resolve().parent / "imagenes"
sys.path.insert(0, str(DIR_IMAGENES))
for _flujo in (sys.stdout, sys.stderr):  # -I ignora PYTHONIOENCODING y la consola no es UTF-8
    _flujo.reconfigure(encoding="utf-8", errors="replace")

import config  # noqa: E402

from PIL import Image, ImageOps, UnidentifiedImageError  # noqa: E402

EXTENSIONES = {".jpg", ".jpeg", ".png", ".webp", ".avif"}
HOST_PRODUCCION = "ep-frosty-hill-ar7xwqkz"
CSV_POR_DEFECTO = config.REPORTES / "emparejamiento-fotos.csv"

# Palabras que no distinguen un producto de otro.
RUIDO = {
    "X", "TAB", "TABS", "TB", "TABLETA", "TABLETAS", "CAP", "CAPS", "CAPSULA", "CAPSULAS", "CAJA", "CJA", "CJAX",
    "CAJ", "UND", "UNID", "UNIDADES", "UN", "UNI", "FCO", "FCOX", "FRASCO", "SOB", "SOBRE", "SOBRES", "AMP",
    "AMPOLLA", "COMP", "COMPR", "REC", "DE", "LA", "EL", "CON", "Y", "BLANDA", "BLANDAS", "BL", "MG", "ML",
    "GR", "G", "MCG", "UI",
}
# Tallas y medidas: si difieren, NO es el mismo producto (pero sí puede compartir foto).
TALLAS = {"XS", "S", "M", "L", "XL", "XXL", "P", "G", "XG", "XXG", "XXXG", "RN", "PRE", "CHICO", "MEDIANO", "GRANDE"}


def normalizar(texto: str) -> str:
    t = unicodedata.normalize("NFKD", texto or "").encode("ascii", "ignore").decode()
    t = re.sub(r"(\d),(\d)", r"\1.\2", t.upper())
    t = re.sub(r"(\d)([A-Z])", r"\1 \2", t)  # 500MG -> 500 MG
    t = re.sub(r"([A-Z])(\d)", r"\1 \2", t)  # X100 -> X 100
    return re.sub(r"[^A-Z0-9.]+", " ", t).replace(" . ", " ").strip(" .")


def numeros(t: str) -> set[str]:
    return {n.rstrip(".").lstrip("0") or "0" for n in re.findall(r"\d+(?:\.\d+)?", t)}


def palabras(t: str) -> set[str]:
    return {p for p in t.split() if p.isalpha() and p not in RUIDO and len(p) > 1}


def tallas_de(t: str) -> set[str]:
    return {p for p in re.sub(r"\bT\b", " ", t).split() if p in TALLAS}


@dataclass
class Producto:
    id: int
    nombre: str
    laboratorio: str
    stock: int
    imagen: str
    codigo_barras: str
    norm: str = ""
    nums: set = field(default_factory=set)
    pals: set = field(default_factory=set)

    @property
    def tiene_foto(self) -> bool:
        i = (self.imagen or "").strip().lower()
        return bool(i) and i != config.IMAGEN_RESPALDO

    @property
    def raiz_talla(self) -> str:
        """Nombre sin la talla: agrupa GUANTES M / GUANTES L."""
        return " ".join(p for p in re.sub(r"\bT\b", " ", self.norm).split() if p not in TALLAS)


@dataclass
class Fila:
    archivo: str
    estado: str  # exacta | probable | duda | sin_coincidencia | asignada | ignorar | error
    producto_ids: list[int]
    puntaje: float = 0.0
    alternativas: str = ""
    tallas_sugeridas: str = ""
    nota: str = ""


def cargar_productos() -> list[Producto]:
    with config.conectar(solo_lectura=True) as cx, cx.cursor() as cur:
        cur.execute("""SELECT id, nombre, coalesce(laboratorio,''), stock, coalesce(imagen,''), coalesce(trim(codigo_barras),'')
                       FROM productos ORDER BY id""")
        productos = [Producto(*r) for r in cur.fetchall()]
    for p in productos:
        p.norm = normalizar(p.nombre)
        p.nums = numeros(p.norm)
        p.pals = palabras(p.norm)
    return productos


def puntuar(archivo_norm: str, p: Producto) -> float:
    """0..1. Penaliza fuerte si los números (concentración, cantidad) o las tallas no cuadran."""
    pals_a, nums_a = palabras(archivo_norm), numeros(archivo_norm)
    if not pals_a or not (pals_a & p.pals):
        return 0.0
    jaccard = len(pals_a & p.pals) / len(pals_a | p.pals)
    secuencia = difflib.SequenceMatcher(None, archivo_norm, p.norm).ratio()
    base = 0.55 * secuencia + 0.45 * jaccard
    if nums_a and p.nums:
        if nums_a == p.nums:
            base += 0.10
        elif not (nums_a <= p.nums or p.nums <= nums_a):
            base -= 0.30
    ta, tp = tallas_de(archivo_norm), tallas_de(p.norm)
    if ta and tp and ta != tp:
        base -= 0.30
    return max(0.0, min(1.0, base))


def emparejar(archivo: Path, productos: list[Producto], por_norm: dict[str, list[Producto]]) -> Fila:
    norm = normalizar(archivo.stem)
    exactos = por_norm.get(norm, [])
    if len(exactos) == 1:
        return Fila(archivo.name, "exacta", [exactos[0].id], 1.0)
    ranking = sorted(((puntuar(norm, p), p) for p in productos), key=lambda x: -x[0])[:3]
    alternativas = " | ".join(f"{p.id} {p.nombre} ({s:.2f})" for s, p in ranking[1:] if s >= 0.45)
    mejor_s, mejor = ranking[0]
    segundo_s = ranking[1][0] if len(ranking) > 1 else 0.0
    if mejor_s >= 0.80 and mejor_s - segundo_s >= 0.08:
        estado = "probable"
    elif mejor_s >= 0.55:
        estado = "duda"
    else:
        return Fila(archivo.name, "sin_coincidencia", [], mejor_s,
                    alternativas=f"{mejor.id} {mejor.nombre} ({mejor_s:.2f})" if mejor_s >= 0.35 else "")
    return Fila(archivo.name, estado, [mejor.id], mejor_s, alternativas)


def sugerir_tallas(fila: Fila, por_id: dict[int, Producto], por_raiz: dict[str, list[Producto]]) -> None:
    ids = set(fila.producto_ids)
    hermanos = set()
    for i in fila.producto_ids:
        p = por_id[i]
        if tallas_de(p.norm):
            hermanos |= {h.id for h in por_raiz.get(p.raiz_talla, []) if h.id not in ids}
    if hermanos:
        fila.tallas_sugeridas = ",".join(str(h) for h in sorted(hermanos))


def leer_asignaciones(ruta: Path) -> dict[str, tuple[str, list[int]]]:
    """archivo -> (estado, ids). Las filas con ids escritos a mano pasan a «asignada»;
    estado «ignorar» descarta el archivo."""
    resultado = {}
    with ruta.open(encoding="utf-8-sig", newline="") as f:
        for fila in csv.DictReader(f):
            archivo = (fila.get("archivo") or "").strip()
            if not archivo:
                continue
            ids = [int(x) for x in re.findall(r"\d+", fila.get("producto_ids") or "")]
            estado = (fila.get("estado") or "").strip().lower()
            if estado == "ignorar" or not ids:
                resultado[archivo] = ("ignorar" if estado == "ignorar" else "", [])
            else:
                confirmado = (fila.get("confirmar") or "").strip().lower() in ("si", "sí", "x", "1", "ok")
                resultado[archivo] = ("asignada" if confirmado or estado in ("exacta", "asignada") else estado, ids)
    return resultado


def a_webp(binario: bytes) -> bytes:
    """WebP 600x600, contain sobre blanco, calidad 85 (baja solo si pasa de 80 KB)."""
    try:
        imagen = Image.open(io.BytesIO(binario))
        imagen.load()
    except (UnidentifiedImageError, OSError) as e:
        raise ValueError(f"imagen ilegible ({e.__class__.__name__})") from e
    if min(imagen.size) < 150:
        raise ValueError(f"muy pequeña ({imagen.width}x{imagen.height})")
    imagen = ImageOps.exif_transpose(imagen)
    if imagen.mode in ("RGBA", "LA", "P", "PA"):
        rgba = imagen.convert("RGBA")
        fondo = Image.new("RGBA", rgba.size, (255, 255, 255, 255))
        fondo.alpha_composite(rgba)
        imagen = fondo
    imagen = imagen.convert("RGB")
    lado = config.LADO_WEBP
    copia = ImageOps.contain(imagen, (lado, lado), Image.Resampling.LANCZOS)
    lienzo = Image.new("RGB", (lado, lado), (255, 255, 255))
    lienzo.paste(copia, ((lado - copia.width) // 2, (lado - copia.height) // 2))
    for calidad in (85, 80, 75, 70, 65, 60):
        salida = io.BytesIO()
        lienzo.save(salida, "WEBP", quality=calidad, method=6)
        if salida.tell() <= config.BYTES_MAXIMOS_WEBP or calidad == 60:
            return salida.getvalue()
    raise AssertionError("inalcanzable")


def clave_r2(p: Producto, webp: bytes) -> str:
    codigo = re.sub(r"\D", "", p.codigo_barras)
    base = codigo if len(codigo) in (8, 13) else f"id-{p.id}"
    return f"{config.CARPETA_BUCKET}/{base}-{hashlib.sha256(webp).hexdigest()[:8]}.webp"


def imprimir_tabla(filas: list[Fila], por_id: dict[int, Producto]) -> None:
    marcas = {"exacta": "OK ", "asignada": "OK*", "probable": "~  ", "duda": "?? ", "sin_coincidencia": "-- ",
              "ignorar": "ign", "error": "ERR"}
    for f in filas:
        destino = "; ".join(f"{i} {por_id[i].nombre}" + (" [ya tiene foto]" if por_id[i].tiene_foto else "")
                            for i in f.producto_ids if i in por_id) or "(sin producto)"
        print(f"{marcas.get(f.estado, '   ')} {f.archivo[:58]:<58} → {destino[:90]}")
        if f.estado in ("duda", "sin_coincidencia") and f.alternativas:
            print(f"      alternativas: {f.alternativas[:150]}")
        if f.tallas_sugeridas:
            print(f"      otras tallas del mismo producto: {f.tallas_sugeridas}")
        if f.nota:
            print(f"      nota: {f.nota}")


def guardar_csv(filas: list[Fila], por_id: dict[int, Producto], ruta: Path) -> None:
    ruta.parent.mkdir(parents=True, exist_ok=True)
    with ruta.open("w", encoding="utf-8-sig", newline="") as f:
        w = csv.writer(f)
        w.writerow(["archivo", "estado", "confirmar", "producto_ids", "nombre_producto", "laboratorio", "stock",
                    "ya_tiene_foto", "puntaje", "alternativas", "tallas_sugeridas", "nota"])
        for fl in filas:
            ps = [por_id[i] for i in fl.producto_ids if i in por_id]
            w.writerow([fl.archivo, fl.estado, "", ",".join(str(p.id) for p in ps), " / ".join(p.nombre for p in ps),
                        " / ".join(p.laboratorio for p in ps), " / ".join(str(p.stock) for p in ps),
                        " / ".join("si" if p.tiene_foto else "no" for p in ps), f"{fl.puntaje:.2f}",
                        fl.alternativas, fl.tallas_sugeridas, fl.nota])


def ejecutar(filas: list[Fila], por_id: dict[int, Producto], carpeta: Path, reemplazar: bool) -> None:
    import r2_storage

    r2 = r2_storage.R2()
    subidas = carpeta / "Subidas"
    subidas.mkdir(exist_ok=True)
    hechos, omitidos = 0, []
    with config.conectar(solo_lectura=False) as cx:
        for f in filas:
            if f.estado != "asignada":  # solo lo revisado en el CSV; lo nuevo espera a la próxima simulación
                continue
            ruta = carpeta / f.archivo
            webp = a_webp(ruta.read_bytes())
            url = None
            actualizados = 0
            with cx.cursor() as cur:
                cur.execute("SET LOCAL lock_timeout = '2s'")
                for i in f.producto_ids:
                    p = por_id[i]
                    if p.tiene_foto and not reemplazar:
                        omitidos.append((f.archivo, i, "ya tiene foto (usa --reemplazar)"))
                        continue
                    if url is None:  # una sola subida aunque la foto sirva a varias tallas
                        clave = clave_r2(p, webp)
                        url = r2.url(clave) if r2.existe(clave) else r2.subir_sin_sobrescribir(clave, webp)
                    condicion = "" if reemplazar else \
                        " AND (imagen IS NULL OR trim(imagen) = '' OR lower(trim(imagen)) = %s)"
                    params = (url, i) + (() if reemplazar else (config.IMAGEN_RESPALDO,))
                    cur.execute("UPDATE productos SET imagen = %s, updated_at = (now() AT TIME ZONE 'America/Lima') "
                                "WHERE id = %s" + condicion, params)
                    if cur.rowcount == 1:
                        actualizados += 1
                    else:
                        omitidos.append((f.archivo, i, "otra foto llegó antes: no se pisa"))
            cx.commit()
            if actualizados:
                hechos += actualizados
                shutil.move(str(ruta), str(subidas / f.archivo))
                print(f"  subida {f.archivo} → {actualizados} producto(s) · {url}")
    print(f"Productos actualizados: {hechos} | omitidos: {len(omitidos)}")
    for o in omitidos:
        print("  omitido", o)


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--carpeta", required=True, type=Path)
    ap.add_argument("--asignaciones", type=Path, help="CSV editado de una simulación anterior")
    ap.add_argument("--salida", type=Path, default=CSV_POR_DEFECTO, help="CSV de emparejamiento a escribir")
    ap.add_argument("--simular", action="store_true", help="(por defecto) no escribe nada")
    ap.add_argument("--ejecutar", action="store_true")
    ap.add_argument("--confirmar-produccion", action="store_true")
    ap.add_argument("--reemplazar", action="store_true", help="permite pisar fotos reales existentes")
    ap.add_argument("--sin-convertir", action="store_true", help="no prueba la conversión (más rápido)")
    args = ap.parse_args()

    if args.ejecutar:
        if HOST_PRODUCCION not in config.url_base_de_datos() or not args.confirmar_produccion:
            raise SystemExit("Para --ejecutar hace falta la URL de production y --confirmar-produccion.")
        if not args.asignaciones:
            raise SystemExit("--ejecutar exige --asignaciones (el CSV revisado).")

    productos = cargar_productos()
    por_id = {p.id: p for p in productos}
    por_norm: dict[str, list[Producto]] = {}
    por_raiz: dict[str, list[Producto]] = {}
    for p in productos:
        por_norm.setdefault(p.norm, []).append(p)
        por_raiz.setdefault(p.raiz_talla, []).append(p)

    archivos = sorted(a for a in args.carpeta.iterdir() if a.is_file() and a.suffix.lower() in EXTENSIONES)
    manual = leer_asignaciones(args.asignaciones) if args.asignaciones else {}
    filas: list[Fila] = []
    for a in archivos:
        if a.name in manual and (manual[a.name][0] in ("asignada", "ignorar") or manual[a.name][1]):
            estado, ids = manual[a.name]
            desconocidos = [i for i in ids if i not in por_id]
            fila = Fila(a.name, estado or "duda", [i for i in ids if i in por_id], 1.0)
            if desconocidos:
                fila.estado, fila.nota = "error", f"ids inexistentes: {desconocidos}"
        else:
            fila = emparejar(a, productos, por_norm)
        if fila.producto_ids:
            sugerir_tallas(fila, por_id, por_raiz)
        if not args.sin_convertir and fila.estado != "ignorar":
            try:
                webp = a_webp(a.read_bytes())
                fila.nota = (fila.nota + "; " if fila.nota else "") + f"webp {len(webp) // 1024} KB"
            except ValueError as e:
                fila.estado, fila.nota = "error", str(e)
        filas.append(fila)

    # Un producto con dos fotos propuestas es una duda, no una decisión.
    usos: dict[int, list[str]] = {}
    for f in filas:
        if f.estado in ("exacta", "asignada", "probable"):
            for i in f.producto_ids:
                usos.setdefault(i, []).append(f.archivo)
    for f in filas:
        repetidos = [i for i in f.producto_ids if len(usos.get(i, [])) > 1]
        if repetidos and f.estado in ("exacta", "probable"):
            f.estado = "duda"
            f.nota = (f.nota + "; " if f.nota else "") + f"el producto {repetidos} tiene más de una foto propuesta"

    imprimir_tabla(filas, por_id)
    guardar_csv(filas, por_id, args.salida)
    resumen: dict[str, int] = {}
    for f in filas:
        resumen[f.estado] = resumen.get(f.estado, 0) + 1
    ya_con_foto = sum(1 for f in filas if any(por_id[i].tiene_foto for i in f.producto_ids))
    print(f"\nArchivos: {len(filas)} | {resumen} | apuntan a productos que ya tienen foto: {ya_con_foto}")
    print(f"CSV para revisar: {args.salida}")

    if args.ejecutar:
        ejecutar(filas, por_id, args.carpeta, args.reemplazar)
    else:
        print("SIMULACIÓN: no se subió nada a R2, Neon no se modificó y no se movió ningún archivo.")


if __name__ == "__main__":
    main()
