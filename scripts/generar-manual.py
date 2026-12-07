"""Genera docs/MANUAL_USUARIO.html a partir de MANUAL_USUARIO.md.

Uso (desde la raíz del repositorio):
    python scripts/generar-manual.py

El HTML es autocontenido (sin fuentes ni scripts externos) para que se abra
con doble clic en cualquier PC con Windows, aun sin internet. Para el PDF:
    msedge --headless --print-to-pdf=docs/Manual_Usuario_Botica_San_Juan.pdf docs/MANUAL_USUARIO.html
"""
from pathlib import Path

import markdown

RAIZ = Path(__file__).resolve().parent.parent
ORIGEN = RAIZ / "MANUAL_USUARIO.md"
DESTINO = RAIZ / "docs" / "MANUAL_USUARIO.html"

ESTILOS = """
:root { --marca: #0f766e; --texto: #1f2937; --suave: #6b7280; --borde: #cbd5e1; --fondo: #f8fafc; }
* { box-sizing: border-box; }
html { font-size: 17px; }
body { margin: 0; background: var(--fondo); color: var(--texto);
       font-family: "Segoe UI", Calibri, Arial, sans-serif; line-height: 1.6; }
main { max-width: 860px; margin: 0 auto; padding: 2.5rem 2rem 4rem; background: #fff;
       box-shadow: 0 0 0 1px #e2e8f0; min-height: 100vh; }
h1 { color: var(--marca); font-size: 2rem; margin: 0 0 .25rem; }
h2 { color: var(--marca); font-size: 1.45rem; margin: 2.5rem 0 .75rem; padding-bottom: .3rem;
     border-bottom: 3px solid var(--marca); }
h3 { font-size: 1.15rem; margin: 1.75rem 0 .5rem; }
p, li { font-size: 1rem; }
a { color: var(--marca); }
code { background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 4px; padding: 0 .3em;
       font-family: Consolas, "Courier New", monospace; font-size: .92em; }
strong { color: #111827; }
blockquote { margin: 1.25rem 0; padding: .75rem 1rem; background: #fef3c7; border-left: 5px solid #d97706;
             border-radius: 4px; }
blockquote p { margin: .25rem 0; }
table { width: 100%; border-collapse: collapse; margin: 1rem 0 1.5rem; font-size: .95rem; }
th, td { border: 1px solid var(--borde); padding: .45rem .65rem; text-align: left; vertical-align: top; }
th { background: #e6f4f1; }
tr:nth-child(even) td { background: #f8fafc; }
hr { border: 0; border-top: 1px solid #e2e8f0; margin: 2rem 0; }
.barra { position: sticky; top: 0; z-index: 10; display: flex; justify-content: space-between; align-items: center;
         gap: 1rem; padding: .6rem 1rem; background: var(--marca); color: #fff; }
.barra span { font-weight: 600; }
.barra button { font: inherit; font-weight: 600; cursor: pointer; border: 0; border-radius: 6px;
                padding: .45rem 1rem; background: #fff; color: var(--marca); }
@page { size: A4; margin: 16mm 14mm; }
@media print {
  html { font-size: 11.5pt; }
  body { background: #fff; }
  .barra { display: none; }
  main { max-width: none; padding: 0; box-shadow: none; }
  h2 { break-before: page; }
  h2:first-of-type { break-before: auto; }
  h2, h3 { break-after: avoid; }
  table, blockquote, pre { break-inside: avoid; }
  a { color: inherit; text-decoration: none; }
}
"""


def main() -> None:
    texto = ORIGEN.read_text(encoding="utf-8")
    cuerpo = markdown.markdown(
        texto,
        extensions=["tables", "toc", "sane_lists"],
        extension_configs={"toc": {"slugify": slug}},
        output_format="html5",
    )
    html = f"""<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manual de usuario · Botica San Juan</title>
<style>{ESTILOS}</style>
</head>
<body>
<div class="barra"><span>Manual de usuario · Botica San Juan</span>
<button type="button" onclick="window.print()">Imprimir o guardar en PDF</button></div>
<main>
{cuerpo}
</main>
</body>
</html>
"""
    DESTINO.parent.mkdir(exist_ok=True)
    DESTINO.write_text(html, encoding="utf-8")
    print(f"Generado {DESTINO.relative_to(RAIZ)}")


def slug(valor: str, separador: str) -> str:
    """Mismo formato de ancla que GitHub, para que el índice del .md funcione."""
    import re

    valor = valor.strip().lower()
    valor = re.sub(r"[^\w\- ]", "", valor)
    return valor.replace(" ", separador)


if __name__ == "__main__":
    main()
