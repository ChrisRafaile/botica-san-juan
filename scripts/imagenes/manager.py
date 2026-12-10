"""Flujo de fotografías del catálogo: buscar, previsualizar, aprobar y publicar.

    python -I scripts/imagenes/manager.py upcitemdb [--limite 90]
    python -I scripts/imagenes/manager.py catalogo
    python -I scripts/imagenes/manager.py visor
    python -I scripts/imagenes/manager.py subir --aprobados RUTA.json --objetivo rama   [--ejecutar]
    python -I scripts/imagenes/manager.py subir --aprobados RUTA.json --objetivo produccion --confirmar-produccion [--ejecutar]

Todo lo que no es «subir --ejecutar» es de solo lectura para Neon y no toca R2.
Variables: NEON_DATABASE_URL (host directo), R2_* (solo para subir).
"""
from __future__ import annotations

import argparse
import csv
import html
import json
import sys
import time
from datetime import datetime
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
for _flujo in (sys.stdout, sys.stderr):  # la consola de Windows no es UTF-8 y -I ignora PYTHONIOENCODING
    _flujo.reconfigure(encoding="utf-8", errors="replace")

import config  # noqa: E402
import converter  # noqa: E402
import matcher  # noqa: E402
import validator  # noqa: E402

MANIFIESTO_UPC = config.PREVIEW / "manifiesto_upcitemdb.json"
MANIFIESTO_CAT = config.PREVIEW / "manifiesto_catalogos.json"
HOST_PRODUCCION = "ep-frosty-hill-ar7xwqkz"  # endpoint de la rama production (br-dark-cake-arsm7sqv)
USER_AGENT = "BoticaSanJuanCatalogo/1.0"

CONSULTA_PENDIENTES = """
SELECT id, coalesce(trim(codigo_barras), '') AS codigo_barras, nombre, coalesce(concentracion, '') AS concentracion,
       coalesce(presentacion, '') AS presentacion, coalesce(laboratorio, '') AS laboratorio, stock AS stock_actual
FROM productos
WHERE imagen IS NULL OR trim(imagen) = '' OR lower(trim(imagen)) = %s
ORDER BY stock DESC, id
"""


# ----------------------------------------------------------------- utilidades

def ahora() -> str:
    return datetime.now().astimezone().isoformat(timespec="seconds")


def leer_json(ruta: Path, defecto):
    return json.loads(ruta.read_text(encoding="utf-8")) if ruta.exists() else defecto


def guardar_json(ruta: Path, datos) -> None:
    ruta.parent.mkdir(parents=True, exist_ok=True)
    temporal = ruta.with_suffix(".tmp")
    temporal.write_text(json.dumps(datos, ensure_ascii=False, indent=2), encoding="utf-8")
    temporal.replace(ruta)


def pendientes() -> list[dict]:
    with config.conectar(solo_lectura=True) as cx, cx.cursor() as cur:
        cur.execute(CONSULTA_PENDIENTES, (config.IMAGEN_RESPALDO,))
        nombres = [d[0] for d in cur.description]
        return [dict(zip(nombres, r)) for r in cur.fetchall()]


def clave_r2(producto: dict) -> str:
    codigo = validator.limpiar(producto.get("codigo_barras"))
    sufijo = codigo if validator.clasificar(codigo) in ("ean13", "ean8") else f"id-{producto['id']}"
    return f"{config.CARPETA_BUCKET}/{sufijo}.webp"


def entrada_base(producto: dict, fuente: str) -> dict:
    return {
        "producto_id": int(producto["id"]),
        "codigo_barras": producto.get("codigo_barras") or "",
        "nombre": producto["nombre"],
        "concentracion": producto.get("concentracion") or "",
        "presentacion": producto.get("presentacion") or "",
        "laboratorio": producto.get("laboratorio") or "",
        "stock": int(producto.get("stock_actual") or 0),
        "fuente": fuente,
        "clave_r2": clave_r2(producto),
    }


def guardar_preview(entrada: dict, binario: bytes) -> dict:
    convertida = converter.a_webp_catalogo(binario)
    nombre = f"{entrada['fuente']}-{entrada['producto_id']}.webp"
    (config.PREVIEW / nombre).write_bytes(convertida.webp)
    entrada.update({
        "archivo_preview": nombre,
        "mime_origen": convertida.mime_origen,
        "ancho_origen": convertida.ancho_origen,
        "alto_origen": convertida.alto_origen,
        "bytes_webp": len(convertida.webp),
    })
    return entrada


# ----------------------------------------------------------------- UPCitemdb

def cmd_upcitemdb(args) -> None:
    import requests

    config.PREVIEW.mkdir(parents=True, exist_ok=True)
    manifiesto = leer_json(MANIFIESTO_UPC, {"fuente": "upcitemdb", "consultados": {}, "coincidencias": []})
    ya = manifiesto["consultados"]

    candidatos = [p for p in pendientes() if int(p["stock_actual"]) > 0 and validator.es_ean13_valido(p["codigo_barras"])]
    vistos, lote = set(), []
    for p in candidatos:
        if p["codigo_barras"] in vistos:
            continue
        vistos.add(p["codigo_barras"])
        lote.append(p)
        if len(lote) >= args.limite:
            break
    lote = [p for p in lote if p["codigo_barras"] not in ya]  # una sola pasada: nunca se repite una consulta
    print(f"EAN-13 a consultar: {len(lote)} (ya consultados antes: {len(ya)})")

    sesion = requests.Session()
    sesion.headers["User-Agent"] = USER_AGENT
    restantes = None
    for n, p in enumerate(lote, 1):
        if restantes is not None and restantes <= 0:
            print("Cuota diaria agotada (X-RateLimit-Remaining = 0). Se detiene sin reintentar.")
            break
        codigo = p["codigo_barras"]
        r = sesion.get("https://api.upcitemdb.com/prod/trial/lookup", params={"upc": codigo}, timeout=20)
        restantes = int(r.headers.get("X-RateLimit-Remaining", restantes if restantes is not None else 1))
        if r.status_code == 429:
            cuerpo = r.json() if r.headers.get("content-type", "").startswith("application/json") else {}
            if cuerpo.get("code") == "TOO_FAST":
                espera = 65
                print(f"  TOO_FAST: espero {espera} s como pide la API")
                time.sleep(espera)
                r = sesion.get("https://api.upcitemdb.com/prod/trial/lookup", params={"upc": codigo}, timeout=20)
                restantes = int(r.headers.get("X-RateLimit-Remaining", restantes))
            else:
                print(f"  429 {cuerpo.get('code', '')}: cuota agotada. Se detiene.")
                break
        if r.status_code != 200:
            ya[codigo] = {"en": ahora(), "estado": f"http_{r.status_code}"}
            guardar_json(MANIFIESTO_UPC, manifiesto)
            time.sleep(args.pausa)
            continue

        items = r.json().get("items") or []
        registro = {"en": ahora(), "estado": "sin_resultado" if not items else "con_resultado", "titulos": [i.get("title") for i in items][:3]}
        ya[codigo] = registro
        entrada = None
        for item in items:
            if validator.limpiar(item.get("ean")) not in (codigo, codigo.lstrip("0")):
                continue
            veredicto = matcher.confirmar_texto(p, f"{item.get('title', '')} {item.get('brand', '')}")
            if veredicto.confianza == "descartada":
                registro["estado"] = "titulo_no_confirma"
                registro["motivo"] = veredicto.motivo
                continue
            for url in item.get("images") or []:
                try:
                    img = sesion.get(url, timeout=20)
                    if img.status_code != 200:
                        continue
                    entrada = entrada_base(p, "upcitemdb")
                    entrada.update({"url_origen": url, "titulo_fuente": item.get("title"), "confianza": veredicto.confianza,
                                    "motivo": f"EAN exacto; {veredicto.motivo}", "encontrada_en": ahora()})
                    guardar_preview(entrada, img.content)
                    break
                except converter.ImagenRechazada as e:
                    registro.setdefault("imagenes_rechazadas", []).append(f"{url[:80]}: {e}")
                    entrada = None
                except requests.RequestException as e:
                    registro.setdefault("imagenes_rechazadas", []).append(f"{url[:80]}: {e.__class__.__name__}")
                    entrada = None
            if entrada:
                break
        if entrada:
            registro["estado"] = "foto_en_preview"
            manifiesto["coincidencias"] = [c for c in manifiesto["coincidencias"] if c["producto_id"] != entrada["producto_id"]]
            manifiesto["coincidencias"].append(entrada)
        elif items and registro["estado"] == "con_resultado":
            registro["estado"] = "sin_imagen_valida"
        guardar_json(MANIFIESTO_UPC, manifiesto)
        print(f"  [{n}/{len(lote)}] {codigo} {p['nombre'][:38]:<38} → {registro['estado']} (quedan {restantes})")
        time.sleep(args.pausa)

    estados: dict[str, int] = {}
    for v in ya.values():
        estados[v["estado"]] = estados.get(v["estado"], 0) + 1
    print("Resumen:", estados, "| fotos en preview:", len(manifiesto["coincidencias"]))


# ----------------------------------------------------------------- catálogos de droguerías / laboratorios

def cmd_catalogo(args) -> None:
    """Modalidad A: {codigo_barras}.jpg|png|webp.  Modalidad B: catalogo_laboratorio.csv."""
    config.CATALOGOS.mkdir(parents=True, exist_ok=True)
    config.PREVIEW.mkdir(parents=True, exist_ok=True)
    emparejador = matcher.Emparejador(pendientes())
    coincidencias, descartes = [], []

    manifiesto_csv = config.CATALOGOS / "catalogo_laboratorio.csv"
    en_csv = set()
    if manifiesto_csv.exists():
        with manifiesto_csv.open(encoding="utf-8-sig", newline="") as f:
            for fila in csv.DictReader(f):
                archivo = (fila.get("archivo") or "").strip()
                en_csv.add(archivo.lower())
                ruta = config.CATALOGOS / archivo
                id_texto = (fila.get("id_producto") or "").strip()
                if id_texto.isdigit():
                    producto = emparejador.por_id.get(int(id_texto))
                    motivo = "id indicado en el manifiesto" if producto else "el id no es un producto pendiente de foto"
                else:
                    producto, motivo = emparejador.por_texto(fila.get("nombre_producto", ""), fila.get("laboratorio"))
                if producto:
                    veredicto = matcher.confirmar_texto(producto, fila.get("nombre_producto") or "")
                    if veredicto.confianza == "descartada":
                        producto, motivo = None, f"{motivo}; {veredicto.motivo}"
                registrar(producto, ruta, "catalogo_b", motivo, coincidencias, descartes,
                          confianza=None if not producto else veredicto.confianza)

    for ruta in sorted(config.CATALOGOS.iterdir()):
        if ruta.suffix.lower() not in (".jpg", ".jpeg", ".png", ".webp") or ruta.name.lower() in en_csv:
            continue
        producto, motivo = emparejador.por_codigo(ruta.stem)
        registrar(producto, ruta, "catalogo_a", motivo, coincidencias, descartes, confianza="alta" if producto else None)

    guardar_json(MANIFIESTO_CAT, {"fuente": "catalogos", "generado_en": ahora(), "coincidencias": coincidencias, "descartes": descartes})
    print(f"Catálogos: {len(coincidencias)} fotos en preview, {len(descartes)} descartadas → {MANIFIESTO_CAT}")


def registrar(producto, ruta: Path, fuente: str, motivo: str, coincidencias: list, descartes: list, confianza) -> None:
    if not producto:
        descartes.append({"archivo": ruta.name, "motivo": motivo})
        return
    if not ruta.exists():
        descartes.append({"archivo": ruta.name, "motivo": "el archivo no existe"})
        return
    if any(c["producto_id"] == int(producto["id"]) for c in coincidencias):
        descartes.append({"archivo": ruta.name, "motivo": f"el producto {producto['id']} ya tiene otra foto en este paquete"})
        return
    entrada = entrada_base(producto, fuente)
    entrada.update({"url_origen": f"archivo:{ruta.name}", "titulo_fuente": ruta.name, "confianza": confianza,
                    "motivo": motivo, "encontrada_en": ahora()})
    try:
        coincidencias.append(guardar_preview(entrada, ruta.read_bytes()))
    except converter.ImagenRechazada as e:
        descartes.append({"archivo": ruta.name, "motivo": str(e)})


# ----------------------------------------------------------------- visor

def todas_las_coincidencias() -> list[dict]:
    datos = []
    for ruta in (MANIFIESTO_UPC, MANIFIESTO_CAT):
        datos += leer_json(ruta, {}).get("coincidencias", [])
    return sorted(datos, key=lambda c: (-c["stock"], c["producto_id"]))


def cmd_visor(args) -> None:
    filas = todas_las_coincidencias()
    upc = leer_json(MANIFIESTO_UPC, {})
    cat = leer_json(MANIFIESTO_CAT, {})
    descartes = [(k, v.get("estado"), v.get("motivo") or "; ".join(v.get("titulos") or [])) for k, v in upc.get("consultados", {}).items()
                 if v.get("estado") != "foto_en_preview"]
    descartes += [(d["archivo"], "catálogo", d["motivo"]) for d in cat.get("descartes", [])]

    tarjetas = []
    for c in filas:
        e = {k: html.escape(str(c.get(k, ""))) for k in c}
        tarjetas.append(f"""
<article class="t {e['confianza']}" data-clave="{e['fuente']}:{e['producto_id']}" data-confianza="{e['confianza']}">
  <img src="../preview_fotos/{e['archivo_preview']}" alt="Foto propuesta para {e['nombre']}" loading="lazy" width="200" height="200">
  <div class="d">
    <h2>{e['nombre']}</h2>
    <p>{e['concentracion']} · {e['presentacion']} · <b>{e['laboratorio']}</b></p>
    <p>ID {e['producto_id']} · EAN {e['codigo_barras'] or '—'} · Stock <b>{e['stock']}</b></p>
    <p>Fuente: {e['fuente']} · <span class="c">{e['confianza']}</span></p>
    <p class="m">{e['motivo']}</p>
    <p class="m">Título en la fuente: {e.get('titulo_fuente', '')}</p>
    <p class="m">Origen {e.get('ancho_origen', '')}×{e.get('alto_origen', '')} {e.get('mime_origen', '')} → WebP {e.get('bytes_webp', '')} B → R2 <code>{e['clave_r2']}</code></p>
    <label><input type="checkbox" class="ok"> Aprobar</label>
  </div>
</article>""")

    filas_descartes = "".join(f"<tr><td>{html.escape(str(a))}</td><td>{html.escape(str(b))}</td><td>{html.escape(str(m))}</td></tr>" for a, b, m in descartes)
    pagina = f"""<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><title>Revisión de fotos del catálogo</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body{{font:14px/1.45 system-ui,sans-serif;margin:0;background:#f4f7f5;color:#17321f}}
header{{position:sticky;top:0;background:#fff;border-bottom:1px solid #d5e2d9;padding:12px 20px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;z-index:1}}
h1{{font-size:18px;margin:0 12px 0 0}} button{{font:inherit;padding:6px 12px;border:1px solid #2f7a4b;background:#fff;border-radius:6px;cursor:pointer}}
button.p{{background:#2f7a4b;color:#fff}} main{{display:grid;grid-template-columns:repeat(auto-fill,minmax(460px,1fr));gap:12px;padding:16px 20px}}
.t{{display:flex;gap:12px;background:#fff;border:2px solid #d5e2d9;border-radius:10px;padding:10px}} .t.sel{{border-color:#2f7a4b;background:#f0faf3}}
.t img{{width:200px;height:200px;object-fit:contain;background:#fff;border:1px solid #e5ece7;border-radius:6px;flex:none}}
.d h2{{font-size:15px;margin:0 0 4px}} .d p{{margin:2px 0}} .m{{color:#53685a;font-size:12px;word-break:break-word}}
.c{{padding:1px 8px;border-radius:99px;background:#e5ece7;font-weight:600}} .alta .c{{background:#cfeedd;color:#14552d}} .media .c{{background:#fdecc8;color:#7a4b00}}
label{{display:inline-block;margin-top:6px;font-weight:600;cursor:pointer}} section{{padding:0 20px 30px}} table{{border-collapse:collapse;width:100%;background:#fff}}
td,th{{border:1px solid #d5e2d9;padding:4px 8px;text-align:left;font-size:12px}} #vacio{{padding:30px 20px;color:#53685a}}
</style></head><body>
<header>
  <h1>Revisión de fotos · {len(filas)} propuestas</h1>
  <button id="alta">Marcar las de confianza alta</button>
  <button id="nada">Desmarcar todo</button>
  <span id="cuenta">0 aprobadas</span>
  <button class="p" id="exportar">Exportar aprobados.json</button>
  <button id="copiar">Copiar IDs</button>
  <small>Generado {html.escape(ahora())}. No sube nada: solo exporta la lista para la etapa 3.</small>
</header>
<main>{''.join(tarjetas) or '<p id="vacio">Todavía no hay fotos propuestas.</p>'}</main>
<section><h2>Sin foto propuesta ({len(descartes)})</h2>
<table><thead><tr><th>EAN / archivo</th><th>Estado</th><th>Motivo / títulos de la fuente</th></tr></thead><tbody>{filas_descartes}</tbody></table></section>
<script>
const t=[...document.querySelectorAll('.t')];
const pintar=()=>{{t.forEach(x=>x.classList.toggle('sel',x.querySelector('.ok').checked));document.getElementById('cuenta').textContent=aprobadas().length+' aprobadas'}};
const aprobadas=()=>t.filter(x=>x.querySelector('.ok').checked).map(x=>x.dataset.clave);
t.forEach(x=>x.querySelector('.ok').addEventListener('change',pintar));
document.getElementById('alta').onclick=()=>{{t.forEach(x=>{{if(x.dataset.confianza==='alta')x.querySelector('.ok').checked=true}});pintar()}};
document.getElementById('nada').onclick=()=>{{t.forEach(x=>x.querySelector('.ok').checked=false);pintar()}};
document.getElementById('exportar').onclick=()=>{{const b=new Blob([JSON.stringify({{aprobados:aprobadas(),exportado_en:new Date().toISOString()}},null,2)],{{type:'application/json'}});const a=document.createElement('a');a.href=URL.createObjectURL(b);a.download='aprobados.json';a.click()}};
document.getElementById('copiar').onclick=()=>navigator.clipboard.writeText(aprobadas().map(c=>c.split(':')[1]).join(','));
</script></body></html>"""
    destino = config.REPORTES / "revision_fotos.html"
    destino.parent.mkdir(parents=True, exist_ok=True)
    destino.write_text(pagina, encoding="utf-8")
    print(f"Visor: {destino} ({len(filas)} propuestas, {len(descartes)} sin foto)")


# ----------------------------------------------------------------- subir (etapa 3)

def cmd_subir(args) -> None:
    url = config.url_base_de_datos()
    es_produccion = HOST_PRODUCCION in url
    if args.objetivo == "rama" and es_produccion:
        raise SystemExit("NEON_DATABASE_URL apunta a producción y pediste --objetivo rama.")
    if args.objetivo == "produccion" and (not es_produccion or not args.confirmar_produccion):
        raise SystemExit("Para producción hace falta la URL de production y --confirmar-produccion.")

    claves = set(leer_json(Path(args.aprobados), {}).get("aprobados", []))
    elegidas = [c for c in todas_las_coincidencias() if f"{c['fuente']}:{c['producto_id']}" in claves]
    print(f"Aprobadas: {len(claves)} | encontradas en manifiestos: {len(elegidas)} | objetivo: {args.objetivo} | {'EJECUTAR' if args.ejecutar else 'SIMULACIÓN'}")

    r2 = None
    if args.ejecutar:
        import r2_storage
        r2 = r2_storage.R2()

    with config.conectar(solo_lectura=not args.ejecutar) as cx:
        with cx.cursor() as cur:
            cur.execute("SELECT count(*), sum(stock) FROM productos")
            antes = cur.fetchone()
        actualizados, omitidos = 0, []
        for i in range(0, len(elegidas), 20):
            with cx.cursor() as cur:
                cur.execute("SET LOCAL lock_timeout = '2s'") if args.ejecutar else None
                for c in elegidas[i:i + 20]:
                    webp = (config.PREVIEW / c["archivo_preview"]).read_bytes()
                    if not args.ejecutar:
                        print(f"  simularía {c['producto_id']} → {c['clave_r2']} ({len(webp)} B)")
                        continue
                    try:
                        url_publica = r2.subir_sin_sobrescribir(c["clave_r2"], webp)
                    except FileExistsError as e:
                        omitidos.append((c["producto_id"], str(e)))
                        continue
                    cur.execute(
                        """UPDATE productos SET imagen = %s, updated_at = (now() AT TIME ZONE 'America/Lima')
                           WHERE id = %s AND (imagen IS NULL OR trim(imagen) = '' OR lower(trim(imagen)) = %s)""",
                        (url_publica, c["producto_id"], config.IMAGEN_RESPALDO),
                    )
                    if cur.rowcount == 1:
                        actualizados += 1
                    else:
                        omitidos.append((c["producto_id"], "ya tenía una foto real: no se pisa"))
            if args.ejecutar:
                cx.commit()
        with cx.cursor() as cur:
            cur.execute("SELECT count(*), sum(stock) FROM productos")
            despues = cur.fetchone()
    print(f"Actualizados: {actualizados} | omitidos: {len(omitidos)} | inventario antes {antes} después {despues}")
    for o in omitidos:
        print("  omitido", o)
    if antes != despues:
        raise SystemExit("ALERTA: cambió el inventario (no debería).")


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)
    u = sub.add_parser("upcitemdb")
    u.add_argument("--limite", type=int, default=90)
    u.add_argument("--pausa", type=float, default=11.0, help="segundos entre consultas (límite de ráfaga de la API gratuita)")
    sub.add_parser("catalogo")
    sub.add_parser("visor")
    s = sub.add_parser("subir")
    s.add_argument("--aprobados", required=True)
    s.add_argument("--objetivo", choices=["rama", "produccion"], required=True)
    s.add_argument("--confirmar-produccion", action="store_true")
    s.add_argument("--ejecutar", action="store_true")
    args = ap.parse_args()
    {"upcitemdb": cmd_upcitemdb, "catalogo": cmd_catalogo, "visor": cmd_visor, "subir": cmd_subir}[args.cmd](args)


if __name__ == "__main__":
    main()
