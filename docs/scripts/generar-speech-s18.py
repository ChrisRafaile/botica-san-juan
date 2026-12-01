#!/usr/bin/env python3
"""Genera SPEECH-SUSTENTACION-S18-Botica-San-Juan-ChristopherRafaile.docx y .pdf.

Lee `docs/entregables/SPEECH-SUSTENTACION-S18.md` y resuelve los marcadores:
  - {{PAG:<rótulo>}}     -> número de página impreso del apartado/capítulo/anexo en el PDF final
  - {{FIG:<archivo>}}    -> «Figura N» real en el capítulo XXVI del .docx final
  - {{PAGFIG:<archivo>}} -> número de página impreso de esa figura en el PDF final

Uso:
    python -X utf8 docs/scripts/generar-speech-s18.py
    python -X utf8 docs/scripts/generar-speech-s18.py --sin-informe
    python -X utf8 docs/scripts/generar-speech-s18.py --informe-pdf ruta.pdf --informe-docx ruta.docx
"""
from __future__ import annotations

import argparse
import hashlib
import re
import sys
from pathlib import Path

import pymupdf
from docx import Document
from docx.enum.table import WD_TABLE_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml.ns import qn
from docx.shared import Inches, Pt, RGBColor

RAIZ = Path(__file__).resolve().parents[2]
SPEECH_MD_DEFECTO = RAIZ / "docs/entregables/SPEECH-SUSTENTACION-S18.md"
INFORME_MD_DEFECTO = RAIZ / "docs/entregables/INFORME-FINAL-S18.md"
INFORME_PDF_DEFECTO = RAIZ / "docs/entregables/PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.pdf"
INFORME_DOCX_DEFECTO = RAIZ / "docs/entregables/PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.docx"
EVIDENCIAS_DIR = RAIZ / "docs/evidencias/informe-final"

SALIDA_DOCX = RAIZ / "docs/entregables/SPEECH-SUSTENTACION-S18-Botica-San-Juan-ChristopherRafaile.docx"
SALIDA_PDF = RAIZ / "docs/entregables/SPEECH-SUSTENTACION-S18-Botica-San-Juan-ChristopherRafaile.pdf"

PALABRAS_POR_MINUTO = 135
MIN_DURACION_SEG = 5 * 60
MAX_DURACION_SEG = 7 * 60

AZUL = RGBColor(0x1F, 0x3C, 0x6E)
GRIS = RGBColor(0x5A, 0x5A, 0x5A)
VERDE = RGBColor(0x1B, 0x6E, 0x4B)
AMBAR = RGBColor(0x8A, 0x5A, 0x00)

MARCADOR_RE = re.compile(r"\{\{(PAG|FIG|PAGFIG):([^}]+)\}\}")


def mmss(segundos: float) -> str:
    s = round(segundos)
    return f"{s // 60}:{s % 60:02d}"


def extraer_pagina_impresa(texto_pagina: str, indice_1based: int) -> int:
    """Obtiene el número de página impreso en el encabezado/pie del PDF."""
    for linea in texto_pagina.splitlines()[:5]:
        m = re.search(r"\|\s*(\d+)\s*$", linea.strip())
        if m:
            return int(m.group(1))
    for linea in reversed(texto_pagina.splitlines()[-4:]):
        s = linea.strip()
        if s.isdigit():
            return int(s)
    return indice_1based


def es_linea_indice(linea: str) -> bool:
    s = linea.strip()
    return bool(re.search(r"\.{3,}\s*\d+\s*$", s) or re.search(r"\t\d+\s*$", s))


def construir_patron_rotulo(rotulo: str) -> re.Pattern[str]:
    r = rotulo.strip()
    if re.fullmatch(r"\d+(?:\.\d+)*", r):
        return re.compile(rf"^{re.escape(r)}\.(?:\s|$)")
    if re.fullmatch(r"[IVXLCDM]+", r, re.IGNORECASE):
        return re.compile(rf"^{re.escape(r.upper())}\.(?:\s|$)")
    if r.lower().startswith("anexo "):
        letra = r.split(None, 1)[1].strip()
        return re.compile(rf"^ANEXO\s+{re.escape(letra)}\b", re.IGNORECASE)
    return re.compile(rf"^{re.escape(r)}\b", re.IGNORECASE)


def resolver_paginas_pdf(pdf_path: Path, rotulos: set[str]) -> dict[str, int]:
    """Busca cada rótulo en el cuerpo del PDF (saltando el índice) y devuelve su página impresa."""
    doc = pymupdf.open(str(pdf_path))
    patrones = {r: construir_patron_rotulo(r) for r in rotulos}
    encontrados: dict[str, int] = {}

    # Detectar fin del índice: primera página tras la portada que contiene un capítulo del cuerpo sin puntos suspensivos
    inicio_cuerpo = 1
    for i in range(1, len(doc)):
        lineas = doc[i].get_text("text").splitlines()
        tiene_cuerpo = any(
            re.match(r"^(?:I\.|CAPÍTULO\s+I\b|1\.1\.)", ln.strip()) and not es_linea_indice(ln)
            for ln in lineas
        )
        if tiene_cuerpo:
            inicio_cuerpo = i
            break

    for i in range(inicio_cuerpo, len(doc)):
        texto = doc[i].get_text("text")
        pag_impresa = extraer_pagina_impresa(texto, i + 1)
        for linea in texto.splitlines():
            s = linea.strip()
            if not s or es_linea_indice(s):
                continue
            for r, pat in patrones.items():
                if r not in encontrados and pat.match(s):
                    encontrados[r] = pag_impresa

    return encontrados


def leer_figuras_markdown(informe_md: Path) -> list[tuple[list[str], str | None]]:
    """Devuelve [(lista_archivos, primer_existente)] en orden de aparición en INFORME-FINAL-S18.md."""
    resultado: list[tuple[list[str], str | None]] = []
    for linea in informe_md.read_text(encoding="utf-8").splitlines():
        m = re.match(r"^@@FIGURA:([^|]+)\|.*@@\s*$", linea.strip())
        if not m:
            continue
        archivos = [a.strip() for a in m.group(1).split(",") if a.strip()]
        elegido = next((a for a in archivos if (EVIDENCIAS_DIR / a).exists()), None)
        resultado.append((archivos, elegido))
    return resultado


def resolver_figuras_docx(
    docx_path: Path,
    informe_md: Path,
    pdf_path: Path | None,
) -> tuple[dict[str, str], dict[str, int]]:
    """Empareja imágenes del capítulo XXVI del .docx con los nombres solicitados en {{FIG:...}}."""
    doc = Document(str(docx_path))
    in_cap26 = False
    figuras_cap26: list[tuple[int, str, str]] = []  # (num_figura, sha1, pie_texto)
    ultimo_sha1: str | None = None

    for p in doc.paragraphs:
        t = p.text.strip()
        if p.style.name == "Heading 1":
            if t.startswith("XXVI."):
                in_cap26 = True
            elif in_cap26:
                break
        if not in_cap26:
            continue

        blips = p._p.findall(".//" + qn("a:blip"))
        if blips:
            rid = blips[0].get(qn("r:embed"))
            blob = p.part.related_parts[rid].blob
            ultimo_sha1 = hashlib.sha1(blob).hexdigest()

        m = re.match(r"^Figura\s+(\d+)\.\s*(.*)", t)
        if m:
            figuras_cap26.append((int(m.group(1)), ultimo_sha1 or "", t))
            ultimo_sha1 = None

    sha1_a_fig = {sha: num for num, sha, _ in figuras_cap26 if sha}
    slots_md = leer_figuras_markdown(informe_md)

    mapa_fig: dict[str, str] = {}
    mapa_num: dict[str, int] = {}
    for idx, (archivos, elegido) in enumerate(slots_md):
        num_resuelto: int | None = None
        if elegido and (EVIDENCIAS_DIR / elegido).exists():
            sha = hashlib.sha1((EVIDENCIAS_DIR / elegido).read_bytes()).hexdigest()
            num_resuelto = sha1_a_fig.get(sha)
        if num_resuelto is None and idx < len(figuras_cap26):
            num_resuelto = figuras_cap26[idx][0]
        if num_resuelto is not None:
            for a in archivos:
                mapa_fig[a] = f"Figura {num_resuelto}"
                mapa_num[a] = num_resuelto

    mapa_pagfig: dict[str, int] = {}
    if pdf_path and pdf_path.exists():
        pdf = pymupdf.open(str(pdf_path))
        fig_a_pag: dict[int, int] = {}
        for i in range(len(pdf)):
            texto = pdf[i].get_text("text")
            pag_impresa = extraer_pagina_impresa(texto, i + 1)
            for m in re.finditer(r"^Figura\s+(\d+)\.", texto, re.MULTILINE):
                n = int(m.group(1))
                fig_a_pag.setdefault(n, pag_impresa)
        for a, n in mapa_num.items():
            if n in fig_a_pag:
                mapa_pagfig[a] = fig_a_pag[n]

    return mapa_fig, mapa_pagfig


def parsear_speech(speech_md: Path) -> tuple[str, list[dict]]:
    lineas = speech_md.read_text(encoding="utf-8").splitlines()
    titulo = "Guion de Sustentación Final — Botica San Juan (Semana 18)"
    bloques: list[dict] = []
    actual: dict | None = None
    apoyo = False  # tras @@APOYO@@: material de consulta, fuera del reloj del recorrido

    for raw in lineas:
        s = raw.strip()
        if not s:
            continue
        if s == "@@APOYO@@":
            apoyo, actual = True, None
            continue
        if s.startswith("# ") and not s.startswith("## "):
            titulo = s[2:].strip()
            continue
        if s.startswith("## "):
            encabezado = s[3:].strip()
            actual = {"titulo": encabezado, "elementos": [], "apoyo": apoyo}
            bloques.append(actual)
            continue
        if actual is None:
            continue
        if s.startswith("[") and s.endswith("]"):
            actual["elementos"].append(("cue", s))
        elif s.startswith("|"):
            actual["elementos"].append(("tabla", s))
        elif s.startswith("> "):
            actual["elementos"].append(("nota", s[2:].strip()))
        else:
            actual["elementos"].append(("decir", s))

    return titulo, bloques


def sustituir_marcadores(
    bloques: list[dict],
    sin_informe: bool,
    pags: dict[str, int],
    figs: dict[str, str],
    pagfigs: dict[str, int],
) -> tuple[list[tuple[str, str]], list[str]]:
    resueltos: list[tuple[str, str]] = []
    vistos: set[str] = set()
    faltantes: list[str] = []

    def reemplazo(m: re.Match[str]) -> str:
        marca = m.group(0)
        tipo, clave = m.group(1), m.group(2).strip()
        if sin_informe:
            valor = "??"
        elif tipo == "PAG":
            if clave not in pags:
                faltantes.append(marca)
                return marca
            valor = str(pags[clave])
        elif tipo == "FIG":
            if clave not in figs:
                faltantes.append(marca)
                return marca
            valor = figs[clave]
        else:  # PAGFIG
            if clave not in pagfigs:
                faltantes.append(marca)
                return marca
            valor = str(pagfigs[clave])

        if marca not in vistos:
            vistos.add(marca)
            resueltos.append((marca, valor))
        return valor

    for b in bloques:
        nuevos = []
        for tipo, texto in b["elementos"]:
            nuevos.append((tipo, MARCADOR_RE.sub(reemplazo, texto)))
        b["elementos"] = nuevos

    return resueltos, sorted(set(faltantes))


def generar_docx(titulo: str, bloques: list[dict], sin_informe: bool, salida_docx: Path) -> tuple[int, float]:
    doc = Document()
    sec = doc.sections[0]
    sec.top_margin = sec.bottom_margin = Inches(0.7)
    sec.left_margin = sec.right_margin = Inches(0.85)

    normal = doc.styles["Normal"]
    normal.font.name = "Calibri"
    normal.font.size = Pt(12)
    normal.paragraph_format.space_after = Pt(8)
    normal.paragraph_format.line_spacing = 1.25

    # Calcular palabras y tramos por bloque
    total_palabras = 0
    acumulado = 0.0
    filas_reloj = [("Bloque", "Palabras", "Tramo", "Duración")]
    de_apoyo = [b for b in bloques if b.get("apoyo")]
    bloques = [b for b in bloques if not b.get("apoyo")]
    for b in bloques:
        palabras_b = sum(len(t.split()) for tipo, t in b["elementos"] if tipo == "decir")
        dur_b = palabras_b / PALABRAS_POR_MINUTO * 60.0
        b["palabras"] = palabras_b
        b["inicio"] = acumulado
        b["fin"] = acumulado + dur_b
        acumulado += dur_b
        total_palabras += palabras_b
        filas_reloj.append((
            b["titulo"],
            str(palabras_b),
            f"{mmss(b['inicio'])}–{mmss(b['fin'])}",
            mmss(dur_b),
        ))

    # Portada breve
    p_tit = doc.add_paragraph()
    p_tit.alignment = WD_ALIGN_PARAGRAPH.CENTER
    r = p_tit.add_run(titulo)
    r.bold = True
    r.font.size = Pt(19)
    r.font.color.rgb = AZUL

    p_sub = doc.add_paragraph()
    p_sub.alignment = WD_ALIGN_PARAGRAPH.CENTER
    r_sub = p_sub.add_run(
        "Christopher Rafaile  ·  Curso Integrador II: Sistemas  ·  UTP\n"
        "Recorrido en vivo sobre el Informe Final (capítulo XXVI, conclusiones, referencias y anexos)"
    )
    r_sub.font.size = Pt(10.5)
    r_sub.font.color.rgb = GRIS

    p_nota = doc.add_paragraph()
    p_nota.paragraph_format.left_indent = Inches(0.12)
    p_nota.paragraph_format.space_after = Pt(10)
    modo_txt = " (MODO --sin-informe: marcadores en ??)" if sin_informe else ""
    r_nota = p_nota.add_run(
        f"DURACIÓN CALCULADA: {mmss(acumulado)} ({total_palabras} palabras habladas a "
        f"{PALABRAS_POR_MINUTO} ppm).{modo_txt}"
    )
    r_nota.bold = True
    r_nota.italic = True
    r_nota.font.size = Pt(10.5)
    r_nota.font.color.rgb = AMBAR

    # Tabla de reloj por bloque
    p_h_tbl = doc.add_paragraph()
    p_h_tbl.paragraph_format.space_before = Pt(6)
    p_h_tbl.paragraph_format.space_after = Pt(4)
    p_h_tbl.paragraph_format.keep_with_next = True
    r_ht = p_h_tbl.add_run("Reloj de exposición por bloque")
    r_ht.bold = True
    r_ht.font.size = Pt(13)
    r_ht.font.color.rgb = AZUL

    t = doc.add_table(rows=len(filas_reloj), cols=4)
    t.style = "Light Grid Accent 1"
    t.alignment = WD_TABLE_ALIGNMENT.CENTER
    anchos = (3.7, 0.85, 1.15, 0.85)
    for i, fila in enumerate(filas_reloj):
        for j, val in enumerate(fila):
            celda = t.rows[i].cells[j]
            celda.width = Inches(anchos[j])
            celda.text = ""
            run = celda.paragraphs[0].add_run(val)
            run.font.size = Pt(9.5)
            if i == 0:
                run.bold = True

    doc.add_page_break()

    # Bloques del speech
    for idx, b in enumerate(bloques):
        p_h = doc.add_paragraph()
        p_h.paragraph_format.space_before = Pt(0 if idx == 0 else 12)
        p_h.paragraph_format.space_after = Pt(2)
        p_h.paragraph_format.keep_with_next = True
        r_h = p_h.add_run(b["titulo"])
        r_h.bold = True
        r_h.font.size = Pt(14)
        r_h.font.color.rgb = AZUL

        p_rel = doc.add_paragraph()
        p_rel.paragraph_format.space_before = Pt(0)
        p_rel.paragraph_format.space_after = Pt(4)
        p_rel.paragraph_format.keep_with_next = True
        r_rel = p_rel.add_run(
            f"Tiempo calculado  {mmss(b['inicio'])} — {mmss(b['fin'])}  ({b['palabras']} palabras)"
        )
        r_rel.bold = True
        r_rel.font.size = Pt(9.5)
        r_rel.font.color.rgb = GRIS

        for tipo, texto in b["elementos"]:
            if tipo == "cue":
                p_c = doc.add_paragraph()
                p_c.paragraph_format.left_indent = Inches(0.12)
                p_c.paragraph_format.space_before = Pt(2)
                p_c.paragraph_format.space_after = Pt(6)
                r_c = p_c.add_run(texto)
                r_c.italic = True
                r_c.bold = True
                r_c.font.size = Pt(10.5)
                r_c.font.color.rgb = VERDE
            else:
                p_d = doc.add_paragraph(texto)
                p_d.paragraph_format.left_indent = Inches(0.12)

    if de_apoyo:
        anexar_apoyo(doc, de_apoyo)

    salida_docx.parent.mkdir(parents=True, exist_ok=True)
    doc.save(str(salida_docx))
    return total_palabras, acumulado


def sin_markdown(texto: str) -> str:
    """Quita las marcas de código y de cursiva del Markdown (la negrita se trata aparte)."""
    texto = texto.replace("`", "")
    return re.sub(r"(?<!\*)\*(?!\*)([^*]+?)\*(?!\*)", lambda m: m.group(1), texto)


def anexar_apoyo(doc, bloques: list[dict]) -> None:
    """Material de consulta para la exposición en vivo: no suma al reloj del recorrido."""
    doc.add_page_break()
    p = doc.add_paragraph()
    r = p.add_run("Material de apoyo para la exposición en vivo")
    r.bold = True
    r.font.size = Pt(16)
    r.font.color.rgb = AZUL
    p = doc.add_paragraph()
    r = p.add_run("No forma parte del reloj del recorrido: se consulta durante las preguntas o la demostración.")
    r.italic = True
    r.font.size = Pt(10)
    r.font.color.rgb = GRIS

    for b in bloques:
        p_h = doc.add_paragraph()
        p_h.paragraph_format.space_before = Pt(12)
        p_h.paragraph_format.space_after = Pt(2)
        p_h.paragraph_format.keep_with_next = True
        r_h = p_h.add_run(b["titulo"])
        r_h.bold = True
        r_h.font.size = Pt(14)
        r_h.font.color.rgb = AZUL
        palabras = sum(len(t.split()) for tipo, t in b["elementos"] if tipo == "decir")
        if palabras:
            p_rel = doc.add_paragraph()
            p_rel.paragraph_format.keep_with_next = True
            r_rel = p_rel.add_run(f"Duración estimada de lo que se dice: {mmss(palabras / PALABRAS_POR_MINUTO * 60.0)} ({palabras} palabras), más el tiempo de navegación")
            r_rel.bold = True
            r_rel.font.size = Pt(9.5)
            r_rel.font.color.rgb = GRIS
        b["palabras"] = palabras

        filas: list[list[str]] = []

        def volcar_tabla() -> None:
            if not filas:
                return
            t = doc.add_table(rows=len(filas), cols=len(filas[0]))
            t.style = "Light Grid Accent 1"
            t.alignment = WD_TABLE_ALIGNMENT.CENTER
            for i, fila in enumerate(filas):
                for j, val in enumerate(fila):
                    celda = t.rows[i].cells[j]
                    celda.text = ""
                    partes = re.split(r"(\*\*[^*]+\*\*)", val)
                    for parte in partes:
                        run = celda.paragraphs[0].add_run(parte.strip("*") if parte.startswith("**") else parte)
                        run.font.size = Pt(9)
                        run.bold = i == 0 or parte.startswith("**")
            doc.add_paragraph().paragraph_format.space_after = Pt(2)
            filas.clear()

        for tipo, texto in b["elementos"]:
            texto = sin_markdown(texto)
            if tipo == "tabla":
                celdas = [c.strip() for c in texto.strip().strip("|").split("|")]
                if not all(re.fullmatch(r":?-+:?", c) for c in celdas):
                    filas.append(celdas)
                continue
            volcar_tabla()
            if tipo == "cue":
                p_c = doc.add_paragraph()
                p_c.paragraph_format.left_indent = Inches(0.12)
                r_c = p_c.add_run(texto)
                r_c.italic = True
                r_c.bold = True
                r_c.font.size = Pt(10.5)
                r_c.font.color.rgb = VERDE
            elif tipo == "nota":
                p_n = doc.add_paragraph()
                p_n.paragraph_format.left_indent = Inches(0.12)
                r_n = p_n.add_run(texto)
                r_n.font.size = Pt(10)
                r_n.font.color.rgb = AMBAR
            else:
                p_d = doc.add_paragraph(texto)
                p_d.paragraph_format.left_indent = Inches(0.12)
        volcar_tabla()


def exportar_pdf_word(docx_path: Path, pdf_path: Path) -> None:
    import win32com.client  # type: ignore

    word = None
    doc_word = None
    try:
        word = win32com.client.DispatchEx("Word.Application")
        word.Visible = False
        word.DisplayAlerts = 0
        doc_word = word.Documents.Open(str(docx_path.resolve()), ReadOnly=True)
        doc_word.ExportAsFixedFormat(str(pdf_path.resolve()), 17)
    finally:
        if doc_word is not None:
            try:
                doc_word.Close(False)
            except Exception:
                pass
        if word is not None:
            try:
                word.Quit(False)
            except Exception:
                pass


def main() -> int:
    parser = argparse.ArgumentParser(description="Genera el guion de sustentación S18 (.docx y .pdf).")
    parser.add_argument("--speech-md", type=Path, default=SPEECH_MD_DEFECTO)
    parser.add_argument("--informe-md", type=Path, default=INFORME_MD_DEFECTO)
    parser.add_argument("--informe-pdf", type=Path, default=INFORME_PDF_DEFECTO)
    parser.add_argument("--informe-docx", type=Path, default=INFORME_DOCX_DEFECTO)
    parser.add_argument("--sin-informe", action="store_true", help="Sustituye marcadores por ?? sin leer PDF/DOCX.")
    parser.add_argument("--no-pdf", action="store_true", help="Omitir exportación a PDF vía Word COM.")
    args = parser.parse_args()

    titulo, bloques = parsear_speech(args.speech_md)

    rotulos_pag: set[str] = set()
    for b in bloques:
        for _, texto in b["elementos"]:
            for m in MARCADOR_RE.finditer(texto):
                if m.group(1) == "PAG":
                    rotulos_pag.add(m.group(2).strip())

    pags: dict[str, int] = {}
    figs: dict[str, str] = {}
    pagfigs: dict[str, int] = {}

    if not args.sin_informe:
        if not args.informe_pdf.exists():
            print(f"ERROR: No existe el PDF del informe: {args.informe_pdf}", file=sys.stderr)
            return 1
        if not args.informe_docx.exists():
            print(f"ERROR: No existe el DOCX del informe: {args.informe_docx}", file=sys.stderr)
            return 1
        pags = resolver_paginas_pdf(args.informe_pdf, rotulos_pag)
        figs, pagfigs = resolver_figuras_docx(args.informe_docx, args.informe_md, args.informe_pdf)

    resueltos, faltantes = sustituir_marcadores(bloques, args.sin_informe, pags, figs, pagfigs)

    if faltantes:
        print("ERROR: Quedaron marcadores sin resolver:", file=sys.stderr)
        for f in faltantes:
            print(f"  - {f}", file=sys.stderr)
        return 1

    total_palabras, duracion_seg = generar_docx(titulo, bloques, args.sin_informe, SALIDA_DOCX)

    print(f"Palabras habladas: {total_palabras}")
    print(f"Duración total calculada (135 ppm): {mmss(duracion_seg)} ({duracion_seg:.1f} s)")
    print("\nMarcador -> Valor resuelto")
    print("-" * 50)
    for marca, valor in resueltos:
        print(f"  {marca:<36} -> {valor}")

    if not (MIN_DURACION_SEG <= duracion_seg <= MAX_DURACION_SEG):
        print(
            f"\nERROR: Duración {mmss(duracion_seg)} fuera del rango permitido (5:00–7:00).",
            file=sys.stderr,
        )
        return 1

    if not args.no_pdf:
        exportar_pdf_word(SALIDA_DOCX, SALIDA_PDF)
        print(f"\nGenerados:\n  - {SALIDA_DOCX}\n  - {SALIDA_PDF}")
    else:
        print(f"\nGenerado:\n  - {SALIDA_DOCX}")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
