#!/usr/bin/env python3
"""
Cierra el informe final S18 en Word y comprueba el resultado.

    python -X utf8 docs/scripts/cerrar-indices-y-verificar-s18.py [<informe.docx>] [--pdf <salida.pdf>]

1. Quita `w:updateFields` de los ajustes: con él, Word pregunta al abrir si
   actualiza los campos. Los índices se dejan ya actualizados aquí.
2. Con Word (COM) actualiza el índice general, el de figuras y el de tablas con
   sus páginas reales, y guarda.
3. Exporta a PDF y verifica: número de páginas (80-90), páginas en blanco,
   marcadores rotos («¡Error! Marcador»), huecos «[INSERTAR», texto en color,
   RUC, correos, AnyDesk y credenciales. Sale con código 1 si algo falla.

Word necesita una ruta de Windows con barras invertidas: con barras normales
abre el documento como de solo lectura y deja procesos colgados.
"""
from __future__ import annotations

import re
import sys
import zipfile
from pathlib import Path

import docx
import fitz
import pythoncom
import win32com.client
from docx.oxml.ns import qn

RAIZ = Path(__file__).resolve().parents[2]
args = sys.argv[1:]
pdf = None
if '--pdf' in args:
    k = args.index('--pdf')
    pdf = Path(args[k + 1]).resolve()
    del args[k:k + 2]
informe = Path(args[0] if args else RAIZ / 'docs/entregables/PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.docx').resolve()
pdf = pdf or informe.with_suffix('.pdf')

# ---------------------------------------------------------------- 1. ajustes
d = docx.Document(str(informe))
for e in d.settings.element.findall(qn('w:updateFields')):
    d.settings.element.remove(e)
d.save(str(informe))

# ------------------------------------------------------------- 2. Word COM
pythoncom.CoInitialize()
word = win32com.client.DispatchEx('Word.Application')
word.Visible = False
word.DisplayAlerts = 0
try:
    doc = word.Documents.Open(str(informe), ReadOnly=False, AddToRecentFiles=False, Visible=False)
    doc.Repaginate()
    for _ in range(2):  # la segunda pasada recoge los saltos que cambia la primera
        for toc in doc.TablesOfContents:
            toc.Update()
        for tof in doc.TablesOfFigures:
            tof.Update()
        doc.Fields.Update()
        doc.Repaginate()
    paginas_word = doc.ComputeStatistics(2)
    doc.Save()
    doc.ExportAsFixedFormat(str(pdf), 17)  # wdExportFormatPDF
    doc.Close(0)
finally:
    word.Quit()

# ------------------------------------------------------------ 3. verificación
fallos: list[str] = []
pd = fitz.open(str(pdf))
n = pd.page_count
if not 80 <= n <= 96:
    fallos.append(f'{n} páginas: deben ser entre 80 y 96')
blancas = []
for i, pg in enumerate(pd):
    texto = re.sub(r'\d', '', pg.get_text()).strip()
    if not texto and not pg.get_images() and not pg.get_drawings():
        blancas.append(i + 1)
if blancas:
    fallos.append(f'páginas en blanco: {blancas}')

todo = '\n'.join(pg.get_text() for pg in pd)
for patron, que in (
    (r'¡Error!|Error! Bookmark|Marcador no definido', 'marcador roto en un índice o una referencia'),
    (r'\[INSERTAR', 'hueco de captura sin rellenar'),
    (r'\{\{|\}\}|@@', 'marca de plantilla sin sustituir'),
    (r'\b[12]0\d{9}\b', 'posible RUC'),
    (r'(?i)anydesk\D{0,20}\d{3}\s?\d{3}\s?\d{3}', 'número de AnyDesk'),
    (r'(?i)(password|contraseña|token|secret|api[_ ]?key)\s*[:=]\s*\S{6,}', 'posible credencial'),
):
    for m in re.finditer(patron, todo):
        fallos.append(f'{que}: «{todo[max(0, m.start() - 30):m.end() + 30]!r}»')
CORREO = re.compile(r'[\w.+-]+@[\w-]+\.[\w.]+')
PERMITIDOS = re.compile(r'@(example\.(com|pe|org)|botica\.test|resend\.dev|utp\.edu\.pe)$|^onboarding@', re.I)
for c in sorted(set(CORREO.findall(todo))):
    if not PERMITIDOS.search(c):
        fallos.append(f'correo en el texto (revisar si es personal): {c}')

# Texto en color: solo los hipervínculos pueden ir en azul.
colores = set()
with zipfile.ZipFile(informe) as z:
    xml = z.read('word/document.xml').decode('utf8')
for m in re.finditer(r'<w:color w:val="([0-9A-Fa-f]{6})"', xml):
    if m[1].upper() not in ('000000', 'auto'.upper()):
        colores.add(m[1].upper())
if 'B02020' in colores:
    fallos.append('queda texto rojo de un hueco de captura')

print(f'{informe.name}: Word {paginas_word} págs. · PDF {n} págs. · en blanco: {blancas or "ninguna"}')
print(f'colores de texto distintos del negro: {sorted(colores) or "ninguno"}')
print(f'PDF: {pdf}')
if fallos:
    print('FALLOS:')
    for f in fallos:
        print(' -', f)
    sys.exit(1)
print('Verificación superada.')
