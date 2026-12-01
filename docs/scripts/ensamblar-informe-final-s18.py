#!/usr/bin/env python3
"""
Ensambla el informe final (semana 18) a partir del APF3 entregado.

    python -X utf8 docs/scripts/ensamblar-informe-final-s18.py [<APF3.docx> <salida.docx>]

Si se invoca sin argumentos, actualiza directamente
`docs/entregables/PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.docx`
alineando las cifras al corte vigente (v0.9.0) y regenerando el capítulo XXVI
desde `docs/entregables/INFORME-FINAL-S18.md`.

El APF3 es un registro historico: se lee y nunca se escribe. Cada sustitucion
comprueba el texto que espera encontrar y aborta si no esta, para que un APF3
distinto no produzca en silencio un informe a medio corregir.

El RUC y el titular que figuran en el APF3 se retiran del resultado, en el
texto y en las fotografias del anexo A donde el OCR los encontro, igual que el
numero de AnyDesk del equipo de la botica.
"""
from __future__ import annotations

import copy
import hashlib
import io
import re
import sys
from pathlib import Path

import docx
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor
from docx.table import Table
from docx.text.paragraph import Paragraph
from docx.text.run import Run
from PIL import Image, ImageDraw

RAIZ = Path(__file__).resolve().parents[2]
EVID = RAIZ / 'docs/evidencias/informe-final'
CORTES = RAIZ / 'docs/evidencias/cortes'
INFORME = RAIZ / 'docs/entregables/INFORME-FINAL-S18.md'
RUC = re.compile(r'\b[12]0\d{9}\b')

SALIDA_DEFECTO = RAIZ / 'docs/entregables/PROYECTO-FINAL-S18-Botica-San-Juan-ChristopherRafaile.docx'
DATOS = RAIZ / 'docs/scripts/datos-s18'
ARGS = sys.argv[1:]
# --desde BASE: igual que sin argumentos, pero leyendo una copia fija del informe.
# Así se puede repetir el ensamblado sin que cada pasada recorte lo ya recortado.
# --prioridad N aplica solo las N primeras operaciones de sintesis.json.
PRIORIDAD = None
if '--prioridad' in ARGS:
    k = ARGS.index('--prioridad')
    PRIORIDAD = int(ARGS[k + 1])
    del ARGS[k:k + 2]
MODO_ACTUALIZAR = not ARGS or ARGS[0] == '--desde'
if MODO_ACTUALIZAR:
    origen = Path(ARGS[1]) if ARGS else SALIDA_DEFECTO
    salida = SALIDA_DEFECTO
else:
    origen, salida = Path(sys.argv[1]), Path(sys.argv[2])
    if origen.resolve() == salida.resolve():
        sys.exit('La salida no puede ser el propio APF3.')

d = docx.Document(str(origen))
B = list(d.element.body)  # indices del documento ORIGINAL
T = [e for e in B if e.tag == qn('w:tbl')]


def _numero_rotulo(e):
    """('T'|'F', n) si el elemento es un rótulo «Tabla n» o un pie «Figura n. …»."""
    if e.tag != qn('w:p'):
        return None
    t = Paragraph(e, d._body).text.strip()
    m = re.fullmatch(r'Tabla (\d+)', t) or re.match(r'Figura (\d+)\. ', t)
    return (('T' if t.startswith('Tabla') else 'F'), int(m[1])) if m else None


# Número de cada rótulo en el documento de partida: al quitar tablas o figuras,
# las citas del texto se renumeran con esta tabla de equivalencias.
ROTULO_ORIGINAL = {e: n for e in B if (n := _numero_rotulo(e))}


def par(i: int) -> Paragraph:
    return Paragraph(B[i], d._body)


def fijar(p: Paragraph, texto: str) -> None:
    """Cambia el texto conservando el formato del primer tramo con texto."""
    con = [r for r in p.runs if r.text]
    if not con:
        p.add_run(texto)
        return
    con[0].text = texto
    for r in con[1:]:
        r.text = ''


def poner(i: int, espera: str, texto: str) -> None:
    p = par(i)
    assert espera in p.text, f'parrafo {i}: no contiene {espera!r}: {p.text[:80]!r}'
    fijar(p, texto)


def cambia(i: int, a: str, b: str) -> None:
    poner(i, a, par(i).text.replace(a, b))


def celda(t: int, f: int, c: int, espera: str, texto: str) -> None:
    cel = Table(T[t], d._body).rows[f].cells[c]
    assert espera in cel.text, f'tabla {t}[{f},{c}]: {cel.text[:80]!r}'
    fijar(cel.paragraphs[0], texto)
    for p in cel.paragraphs[1:]:
        p._p.getparent().remove(p._p)


if not MODO_ACTUALIZAR:
    # --------------------------------------------------------------- portada
    poner(5, 'TERCER AVANCE', 'PROYECTO FINAL')
    poner(6, 'Semana 13', 'Semana 18: Operación del Servicio · Sistema finalizado en v0.9.0')
    for s in d.sections:
        for p in s.header.paragraphs:
            if 'APF3' in p.text:
                fijar(p, p.text.replace('APF3', 'Proyecto Final'))

    # ------------------------------------------------------ datos reservados
    for t in T:
        for row in Table(t, d._body).rows:
            for c in row.cells:
                for p in c.paragraphs:
                    if RUC.search(p.text):
                        # Solo el dato: en el recuadro del anexo A va dentro de una
                        # frase que se conserva. En 1.1 el titular le sigue entre parentesis.
                        fijar(p, RUC.sub('[dato reservado]', re.sub(r'(' + RUC.pattern + r')\s*\([^)]*\)', lambda m: m[1], p.text)))
    for e in B:
        if e.tag == qn('w:p'):
            p = Paragraph(e, d._body)
            if RUC.search(p.text):
                fijar(p, RUC.sub('[dato reservado]', p.text))

    # Zonas con el RUC, el titular o el AnyDesk, en pixeles de la foto original. Se tapan con
    # un rectangulo opaco: un desenfoque sobre digitos puede revertirse.
    TAPAR = {
        'image74.jpg': [(0, 0, 280, 70)],
        'image76.jpg': [(0, 0, 280, 70)],
        'image85.jpg': [(0, 0, 220, 30)],
        'image82.jpg': [(0, 0, 290, 80), (865, 300, 1520, 368), (125, 495, 260, 960)],
        'image83.jpg': [(625, 285, 1262, 352)],
        'image84.jpg': [(845, 222, 1540, 262), (66, 445, 212, 880)],
    }
    tapadas = set()
    for parte in d.part.package.iter_parts():
        nombre = str(parte.partname).rsplit('/', 1)[-1]
        if nombre in TAPAR:
            foto = Image.open(io.BytesIO(parte.blob)).convert('RGB')
            assert foto.size == (1600, 1204), f'{nombre}: no es la foto esperada'
            for caja in TAPAR[nombre]:
                ImageDraw.Draw(foto).rectangle(caja, fill=(70, 70, 70))
            buf = io.BytesIO()
            foto.save(buf, 'JPEG', quality=88)
            parte._blob = buf.getvalue()
            tapadas.add(nombre)
    assert tapadas == set(TAPAR), f'sin tapar: {set(TAPAR) - tapadas}'

    # -------------------------------------------- estado temporal: III a V, IX
    cambia(337, 'al cierre del Sprint 2', 'al cierre del proyecto (v0.9.0)')
    for f, hu in ((9, 'HU07'), (10, 'HU10'), (11, 'HU11'), (12, 'HU12')):
        assert Table(T[22], d._body).rows[f].cells[1].text == hu
        celda(22, f, 6, 'Pendiente', 'Terminado')
    poner(358, 'se encuentra en ejecución', 'El proyecto está cerrado en v0.9.0 con todos sus Sprints ejecutados. Se conserva el Sprint Backlog de los tres primeros como registro de la planificación; el estado de cada tarea es el final.')
    poner(371, 'en ejecución', '4.3. Sprint 3')
    celda(26, 5, 3, 'En proceso', 'Terminado')
    for f in (6, 7):
        celda(26, f, 3, 'Pendiente', 'Terminado')
    celda(28, 1, 3, 'En curso', 'Cerrada con el Sprint 3')
    celda(28, 6, 3, 'En curso', 'Cerrada: se sustituyó por integración propia')
    for f, e in ((1, 'En entrega'), (2, 'Planificado'), (3, 'Planificado')):
        celda(29, f, 3, e, 'Entregado')
    celda(29, 4, 3, 'Planificado', 'Finalizado · v0.9.0')
    poner(485, 'EN DESARROLLO', 'IX. SISTEMA CONSTRUIDO')
    txt = par(486).text
    poner(486, 'Se distingue de forma', txt[:txt.index('Se distingue de forma')] + 'Las capturas de este capítulo son las del momento en que se construyó cada módulo; las de la versión final están en el capítulo XXVI. El detalle por componente se resume en la Tabla 25.')
    poner(505, 'a la fecha', 'Componentes de la versión final')
    celda(37, 1, 1, '46 migraciones', 'PostgreSQL 16 con 62 migraciones versionadas y 3 537 registros migrados en origen')
    celda(37, 7, 1, '198 pruebas', '526 pruebas de backend (1 764 aserciones) y 217 de frontend, ejecutadas en la integración continua')
    celda(37, 8, 1, 'Cliente conmutable', 'XML firmado, empaquetado, sobre SOAP y CDR; el envío recorre el camino real en modo simulado, sin remisión productiva a la SUNAT')
    celda(37, 8, 2, 'En desarrollo', 'Operativa en modo simulado')
    celda(44, 4, 3, 'en curso', 'Cliente conmutable implementado; la remisión productiva exige credenciales del contribuyente')
    for f, caso in ((9, 'Suites EmpaquetadoSunatTest y EnvioAsincronoSunatTest'), (10, 'IndicadoresTest y exportación CSV')):
        celda(64, f, 2, 'Sin caso', caso)
        celda(64, f, 3, 'Pendiente', 'Cubierto por la suite')
        celda(64, f, 4, 'Programado', 'Pruebas automatizadas')
    for i in range(722, 736):
        if B[i].tag == qn('w:p') and 'se declaran pendientes' in par(i).text:
            fijar(par(i), 'Las dos últimas filas no tienen caso manual ejecutado: las cubre la suite automatizada de los Sprints 5 y 6.')
    cambia(684, '198 pruebas', '526 pruebas')
    poner(737, '198 pruebas', 'La suite reúne 526 pruebas con 1 764 aserciones en el servidor, sobre PostgreSQL 16, y 217 pruebas en el frontend: 743 en total. No es una cifra decorativa: tres de los defectos corregidos los detectó la suite y no una revisión visual.')
    for t in T:
        for row in Table(t, d._body).rows:
            for c in row.cells:
                for p in c.paragraphs:
                    if '198 pruebas' in p.text:
                        fijar(p, re.sub(r'198 pruebas(,| y| con) 603 aserciones(, 13\.31 s)?', '526 pruebas y 1 764 aserciones', p.text))


    # ------------------------------------------------ figuras recapturadas
    def reemplaza_imagen(i_pie: int, espera: str, png: Path, pie: str) -> None:
        poner(i_pie, espera, pie)
        i = i_pie - 1
        while not B[i].findall('.//' + qn('a:blip')):
            i -= 1
        rid, imagen = d.part.get_or_add_image(str(png))
        B[i].findall('.//' + qn('a:blip'))[0].set(qn('r:embed'), rid)
        for ext in B[i].findall('.//' + qn('wp:extent')) + B[i].findall('.//' + qn('a:ext')):
            if ext.get('cx'):
                cx = int(ext.get('cx'))
                cy = int(cx * imagen.px_height / imagen.px_width)
                if cy > int(Cm(17)):
                    cx, cy = int(cx * int(Cm(17)) / cy), int(Cm(17))
                ext.set('cx', str(cx))
                ext.set('cy', str(cy))


    S500 = CORTES / 'CRT-43-suite-500.png'
    reemplaza_imagen(452, 'Figura 11.', RAIZ / 'docs/evidencias/figura11/Figura11-modelo-de-datos.png', 'Figura 11. Modelo de datos conceptual (62 migraciones al cierre v0.9.0). Fuente: Elaboración propia.')
    reemplaza_imagen(509, 'Figura 23.', S500, 'Figura 23. Ejecución de la suite del Backend (corte 500 pruebas y 1 678 aserciones; corte final v0.9.0: 526 pruebas y 1 764 aserciones). Fuente: Elaboración propia.')
    reemplaza_imagen(750, 'Figura 43.', CORTES / 'CRT-44-suite-frontend-209.png', 'Figura 43. Suite automatizada del Frontend (corte 209 pruebas en verde; corte final v0.9.0: 217 pruebas). La del Backend está en la Figura 23. Fuente: Elaboración propia.')
    reemplaza_imagen(1241, 'Figura C.3', S500, 'Figura C.3. Las 500 pruebas con 1 678 aserciones ejecutadas sobre PostgreSQL 16. Fuente: Elaboración propia.')

    # ------------------------------------------------ XX: cierre de la Tabla 64
    poner(852, 'siguen abiertas', 'Este capítulo recoge las observaciones detectadas sobre los avances anteriores y el estado en que queda cada una. Las cuatro que el APF3 dejó abiertas se cierran aquí con su evidencia.')
    poner(858, 'siguen abiertas', '20.2. Observaciones del APF3 cerradas')
    poner(860, 'pendientes', 'Cierre de las observaciones O-B1 a O-B4')
    celda(77, 0, 2, 'Por qué', 'Cómo se cerró')
    for f, e, txt in (
        (1, 'Son capturas', 'CERRADA. Figuras 23 y 43 recapturadas (500/209); corte final v0.9.0: 526 pruebas de backend (1 764 aserciones) y 217 de frontend (743 en total). Evidencia: CRT-39 a CRT-44'),
        (2, 'El dato', 'CERRADA. Diagrama regenerado por script (62 migraciones al cierre v0.9.0). El contrato publicado declara OpenAPI 0.9.0'),
        (3, 'Decisión', 'CERRADA. Texto homologado en Inicio, Estadísticas, Sobre Nosotros y pie: más de 8 años de servicio y +800 productos'),
        (4, 'Todas las', 'CERRADA. La imagen de respaldo responde 200 y 194 productos del catálogo tienen fotografía real en producción (195 en base local); el resto muestra el respaldo'),
    ):
        celda(77, f, 2, e, txt)
    celda(76, 9, 3, 'Figuras 54 a 62', 'Capturas de este capítulo')

# ------------------------------------------------------------ constructores
MODELO = T[77]
FALTAN: list[str] = []


def escribe(p: Paragraph, texto: str) -> None:
    """Texto con **negrita** y `codigo`, heredando el formato del parrafo."""
    modelo = copy.deepcopy(p.runs[0]._r) if p.runs else OxmlElement('w:r')
    for r in list(p.runs):
        p._p.remove(r._r)
    for hijo in list(modelo):
        if hijo.tag != qn('w:rPr'):
            modelo.remove(hijo)
    for trozo in re.split(r'(\*\*.+?\*\*)', texto):
        if not trozo:
            continue
        negrita = trozo.startswith('**') and trozo.endswith('**')
        r = copy.deepcopy(modelo)
        t = OxmlElement('w:t')
        t.set(qn('xml:space'), 'preserve')
        t.text = (trozo[2:-2] if negrita else trozo).replace('`', '')
        r.append(t)
        p._p.append(r)
        if negrita:
            Run(r, p).bold = True


def nueva_tabla(filas: list[list[str]], anchos: list[int]):
    """Clona el estilo de las tablas del informe."""
    tbl = OxmlElement('w:tbl')
    pr = copy.deepcopy(MODELO.find(qn('w:tblPr')))
    fijo = OxmlElement('w:tblLayout')
    fijo.set(qn('w:type'), 'fixed')
    pr.find(qn('w:tblBorders')).addnext(fijo)
    tbl.append(pr)
    grid = OxmlElement('w:tblGrid')
    for a in anchos:
        g = OxmlElement('w:gridCol')
        g.set(qn('w:w'), str(a))
        grid.append(g)
    tbl.append(grid)
    trs = MODELO.findall(qn('w:tr'))
    for k, fila in enumerate(filas):
        assert len(fila) == len(anchos), fila
        base = trs[min(k, 1)]
        tr = OxmlElement('w:tr')
        tr.append(copy.deepcopy(base.find(qn('w:trPr'))))
        for c, texto in enumerate(fila):
            origen_tc = base.findall(qn('w:tc'))[0 if k == 0 or c == 0 else 1]
            tc = copy.deepcopy(origen_tc)
            tc.find(qn('w:tcPr')).find(qn('w:tcW')).set(qn('w:w'), str(anchos[c]))
            ps = tc.findall(qn('w:p'))
            for extra in ps[1:]:
                tc.remove(extra)
            escribe(Paragraph(ps[0], d._body), texto)
            tr.append(tc)
        tbl.append(tr)
    return tbl


class Cursor:
    """Inserta elementos consecutivos delante de uno dado."""

    def __init__(self, antes):
        self.antes = antes

    def clon(self, modelo, texto: str) -> Paragraph:
        e = copy.deepcopy(modelo)
        for m in e.findall(qn('w:bookmarkStart')) + e.findall(qn('w:bookmarkEnd')):
            e.remove(m)
        self.antes.addprevious(e)
        p = Paragraph(e, d._body)
        escribe(p, texto)
        return p

    def h1(self, t):
        return self.clon(B[851], t)

    def h2(self, t):
        return self.clon(B[858], t)

    def h3(self, t):
        return self.clon(B[897], t)

    def normal(self, t):
        return self.clon(B[852], t)

    def vineta(self, t):
        # La lista del informe es numerada y continua: usarla aqui desplazaria
        # la numeracion de las conclusiones.
        p = self.clon(B[852], '• ' + t)
        p.paragraph_format.left_indent = Cm(0.8)
        return p

    def tabla(self, titulo, filas, anchos):
        self.clon(B[859], 'Tabla 0')
        self.clon(B[860], titulo)
        self.antes.addprevious(nueva_tabla(filas, anchos))
        self.clon(B[862], 'Nota. Elaboración propia.')

    def figura(self, png: Path, pie: str, hueco: str = ''):
        p = self.clon(B[862], ' ')
        p.alignment = WD_ALIGN_PARAGRAPH.CENTER
        p.paragraph_format.keep_with_next = True
        p.paragraph_format.line_spacing = 1.0
        if png.exists():
            p.add_run().add_picture(str(png), width=Cm(11.5 if png.name.startswith(('EF-', '1')) and not png.name.startswith(('16', '19')) else 15.5))
        else:
            r = p.add_run(f'[INSERTAR CAPTURA: {png.name} · {hueco}]')
            r.bold = True
            r.font.color.rgb = RGBColor(0xB0, 0x20, 0x20)
            r.font.size = Pt(11)
            FALTAN.append(png.name)
        self.clon(B[874], f'Figura 0. {pie} Fuente: Elaboración propia.')


def quitar(a: int, b: int) -> None:
    for e in B[a:b + 1]:
        e.getparent().remove(e)


def ficha(t: int) -> dict[str, str]:
    return {r.cells[0].text: r.cells[1].text for r in Table(T[t], d._body).rows}


def recorta(v: str, n: int = 1) -> str:
    return '. '.join(v.split('. ')[:n]).rstrip('.') + '.'


if not MODO_ACTUALIZAR:
    # ------------------------------------------------ XXI: solicitudes
    fichas = [ficha(t) for t in range(80, 86)]
    assert [f['Código'] for f in fichas] == [f'SOL-00{n}' for n in range(1, 7)]
    poner(895, '21.3', '21.3. Resumen de las seis solicitudes y caso detallado')
    poner(896, 'se recorre entero', 'Las seis solicitudes recorrieron los siete pasos del ciclo. Se resumen en una tabla y se detalla solo SOL-004, la única rechazada y la que mejor justifica el paso de autorización. Las fichas completas están en las issues #14 a #19 del repositorio.')
    Cursor(B[897]).tabla(
        'Resumen de atención de las solicitudes',
        [['Código', 'Solicitante y prioridad', 'Requiere aprobación', 'Solución brindada', 'Estado']]
        + [[f['Código'], f"{f['Solicitante']} · {f['Prioridad']}", recorta(f['¿Requiere aprobación?']), recorta(f['Solución brindada']), f['Estado final'].split('. ')[0]] for f in fichas],
        [1000, 1900, 1500, 3470, 1200])
    for i in (*range(897, 939), *range(953, 981)):
        B[i].getparent().remove(B[i])

    # ------------------------------------------------ XXII: cambios
    exp = [ficha(t) for t in range(94, 99)]


    def paso(e: dict[str, str], n: int) -> str:
        return next(v for k, v in e.items() if k.startswith(str(n)))


    poner(1040, '22.9', '22.9. Resumen de los expedientes de cambio')
    poner(1041, 'Los seis pasos', 'Los seis pasos del procedimiento se recorrieron en los cinco cambios. Se resumen aquí; el caso detallado es CAM-001, desarrollado en el apartado 22.2.')
    PENDIENTE = 'la migración sobre producción queda pendiente de ventana.'
    assert PENDIENTE in paso(exp[2], 4)
    Cursor(B[1042]).tabla(
        'Resumen de los expedientes CAM-001 a CAM-005',
        [['Código', 'Qué motivó el cambio', 'Prueba y vuelta atrás', 'Trazabilidad']]
        + [[f'CAM-00{n}', recorta(paso(e, 1)), paso(e, 4).replace(PENDIENTE, 'la migración se aplicó con el despliegue posterior.'), paso(e, 5)] for n, e in enumerate(exp, 1)],
        [1000, 2500, 3270, 2300])
    quitar(1042, 1066)
    cambia(1067, 'estas cinco fichas dejan', 'este resumen deja')
    poner(1033, '22.8', '22.8. Cambios propuestos: estado al cierre')
    poner(1034, 'no implementados', 'Estos cambios se registraron y analizaron por separado para que el registro del apartado 22.4 siga diciendo la verdad sobre lo que se hizo. CR-P01 se ejecutó en v0.7.0 (PR #61); CR-P02 y CR-P03 quedan como propuestas no ejecutadas.')
    poner(1036, 'pendientes', 'Cambios propuestos y su estado al cierre del proyecto')

    # ------------------------------------------------ XXV: compromisos
    poner(1113, '25.4', '25.4. Cierre de los compromisos')
    poner(1115, 'Sprint 7', 'Estado final de las acciones comprometidas')
    celda(104, 0, 2, 'Indicador', 'Estado final')
    for f, txt in (
        (1, 'Cumplida: figuras 23 y 43 recapturadas'),
        (2, 'Cumplida: figura 11 regenerada (62 migraciones al cierre v0.9.0)'),
        (3, 'Cumplida en parte: 194 productos con fotografía real en producción de 884 (195 en base local)'),
        (4, 'Cumplida en parte: AutorizacionRolTest y AccesoDocumentosTributariosTest'),
        (5, 'Trabajo futuro: prueba de carga p95 sobre búsqueda (RNF03)'),
    ):
        celda(104, f, 2, '', txt)

    # ------------------------------------------------ XXVI: operacion (28 a 34)
    poner(1118, 'XXVI.', 'XXVII. CONCLUSIONES')
    poner(1129, 'XXVII.', 'XXVIII. REFERENCIAS')
    cur = Cursor(B[1118])
else:
    import json

    def _titulo(i):
        return Paragraph(B[i], d._body).text.strip() if B[i].tag == qn('w:p') else ''

    _xxvi = next(i for i in range(len(B)) if _titulo(i) == 'XXVI. OPERACIÓN DEL SISTEMA')
    _xxvii = next(i for i in range(len(B)) if _titulo(i) == 'XXVII. CONCLUSIONES')

    # ---------------------------------------- síntesis (datos-s18/sintesis.json)
    # Rangos [desde, hasta] de índices del documento de partida, en orden de prioridad.
    SINTESIS = json.loads((DATOS / 'sintesis.json').read_text(encoding='utf8')) if (DATOS / 'sintesis.json').exists() else []
    if isinstance(SINTESIS, dict):  # {"aplicar": N, "operaciones": [...]}: N es el corte medido
        PRIORIDAD = SINTESIS['aplicar'] if PRIORIDAD is None else PRIORIDAD
        SINTESIS = SINTESIS['operaciones']
    if PRIORIDAD is not None:
        SINTESIS = SINTESIS[:PRIORIDAD]
    _indice = lambda v: int(str(v).strip('[]'))
    for op in SINTESIS:
        a, b = _indice(op['desde']), _indice(op['hasta'])
        assert a <= b and not (a <= _xxvii and b >= _xxvi), f'rango fuera de lo heredado: {op}'
        assert all(B[i].tag != qn('w:p') or Paragraph(B[i], d._body).style.name != 'Heading 1' for i in range(a, b + 1)), f'el rango quita un capítulo: {op}'
        vivos = [i for i in range(a, b + 1) if B[i].getparent() is not None]
        if op['op'] == 'resumir':
            destino = next((i for i in vivos if B[i].tag == qn('w:p') and Paragraph(B[i], d._body).style.name == 'Normal'
                            and not _numero_rotulo(B[i]) and not B[i].findall('.//' + qn('a:blip'))), None)
            assert destino is not None, f'resumir sin párrafo normal en el rango: {op}'
            escribe(Paragraph(B[destino], d._body), op['texto'])
            vivos.remove(destino)
        else:
            assert op['op'] == 'quitar', op
        for i in vivos:
            B[i].getparent().remove(B[i])

    # ---------------------------------- coherencia (datos-s18/coherencia.json)
    COHERENCIA = json.loads((DATOS / 'coherencia.json').read_text(encoding='utf8')) if (DATOS / 'coherencia.json').exists() else []
    SIN_APLICAR = []
    _parrafos = [p for p in d.paragraphs if not (p.style.name or '').lower().startswith('toc')]
    _parrafos += [q for t in d.tables for r in t.rows for c in r.cells for q in c.paragraphs]
    for regla in COHERENCIA:
        hechos = 0
        for q in _parrafos:
            # "exacto": la celda o el párrafo entero (una «Figura 5» suelta sin tocar «Figura 54»).
            if (q.text.strip() == regla['buscar']) if regla.get('exacto') else (regla['buscar'] in q.text):
                fijar(q, q.text.replace(regla['buscar'], regla['reemplazar']))
                hechos += 1
        if not hechos:
            SIN_APLICAR.append(regla['buscar'][:70])

    # En modo actualizar, actualizamos las cifras de I-XXV y Anexos y regeneramos XXVI
    REEMPLAZOS = [
        ('v0.8.0', 'v0.9.0'),
        ('500 pruebas de backend (1 678 aserciones) y 209 de frontend', '526 pruebas de backend (1 764 aserciones) y 217 de frontend'),
        ('500 pruebas con 1 678 aserciones en el servidor, sobre PostgreSQL 16, y 209 pruebas en el frontend: 709 en total', '526 pruebas con 1 764 aserciones en el servidor, sobre PostgreSQL 16, y 217 pruebas en el frontend: 743 en total'),
        ('500 pruebas y 1 678 aserciones', '526 pruebas y 1 764 aserciones (corte v0.9.0; captura de corte 500)'),
        ('209 pruebas en verde', '217 pruebas en verde (corte v0.9.0; captura de corte 209)'),
        ('61 migraciones, contadas por script', '62 migraciones al cierre v0.9.0'),
        ('61 migraciones versionadas', '62 migraciones versionadas'),
        ('61 migraciones', '62 migraciones'),
        ('OpenAPI 0.8.0', 'OpenAPI 0.9.0'),
        ('195 productos del catálogo tienen fotografía real (194 medidos en producción)', '194 productos del catálogo tienen fotografía real en producción (195 en base local)'),
        ('Cumplida en parte: 195 productos con fotografía real', 'Cumplida en parte: 194 productos con fotografía real en producción de 884'),
        ('No ejecutada: RNF03 queda pendiente de prueba de carga', 'Trabajo futuro: prueba de carga p95 sobre búsqueda (RNF03)'),
    ]
    for p in d.paragraphs:
        if (p.style.name or '').startswith('toc'):
            continue
        t = p.text
        for a, b in REEMPLAZOS:
            if a in t:
                t = t.replace(a, b)
        if t != p.text:
            fijar(p, t)
    for tabla in d.tables:
        for row in tabla.rows:
            for c in row.cells:
                for p in c.paragraphs:
                    t = p.text
                    for a, b in REEMPLAZOS:
                        if a in t:
                            t = t.replace(a, b)
                    if t != p.text:
                        fijar(p, t)

    # Localizar XXVI y XXVII para reemplazar el bloque del capitulo XXVI
    i_xxvi = next(idx for idx, el in enumerate(B) if el.tag == qn('w:p') and Paragraph(el, d._body).text.strip() == 'XXVI. OPERACIÓN DEL SISTEMA')
    i_xxvii = next(idx for idx, el in enumerate(B) if el.tag == qn('w:p') and Paragraph(el, d._body).text.strip() == 'XXVII. CONCLUSIONES')
    # Guardar prototipos de estilo desde el documento antes de borrar XXVI
    PROTO = {
        'h1': copy.deepcopy(B[i_xxvi]),
        'h2': copy.deepcopy(next(el for el in B[i_xxvi:i_xxvii] if el.tag == qn('w:p') and Paragraph(el, d._body).style.name == 'Heading 2')),
        'h3': copy.deepcopy(next(el for el in B[i_xxvi:i_xxvii] if el.tag == qn('w:p') and Paragraph(el, d._body).style.name == 'Heading 3')),
        'normal': copy.deepcopy(B[i_xxvi + 1]),
        'tbl_lbl': copy.deepcopy(next(el for el in B[i_xxvi:i_xxvii] if el.tag == qn('w:p') and re.fullmatch(r'Tabla \d+', Paragraph(el, d._body).text.strip()))),
        'tbl_tit': copy.deepcopy(next(el for el in B[i_xxvi:i_xxvii] if el.tag == qn('w:p') and re.fullmatch(r'Tabla \d+', Paragraph(el.getprevious(), d._body).text.strip() if el.getprevious() is not None and el.getprevious().tag == qn('w:p') else ''))),
        'nota': copy.deepcopy(next(el for el in B[i_xxvi:i_xxvii] if el.tag == qn('w:p') and Paragraph(el, d._body).text.strip() == 'Nota. Elaboración propia.')),
        'fig': copy.deepcopy(next(el for el in B[i_xxvi:i_xxvii] if el.tag == qn('w:p') and re.match(r'Figura \d+\. ', Paragraph(el, d._body).text.strip()))),
    }
    for el in B[i_xxvi:i_xxvii]:
        if el.getparent() is not None:
            el.getparent().remove(el)
    cur = Cursor(B[i_xxvii])
    cur.h1 = lambda t: cur.clon(PROTO['h1'], t)
    cur.h2 = lambda t: cur.clon(PROTO['h2'], t)
    cur.h3 = lambda t: cur.clon(PROTO['h3'], t)
    cur.normal = lambda t: cur.clon(PROTO['normal'], t)

    def _vineta_upd(t):
        # Cursor.vineta clona B[852], que solo es un párrafo normal en el APF3: aquí
        # sería un pie de figura (centrado y en cursiva).
        p = cur.clon(PROTO['normal'], '• ' + t)
        p.paragraph_format.left_indent = Cm(0.8)
        p.paragraph_format.first_line_indent = Cm(-0.4)
        p.alignment = WD_ALIGN_PARAGRAPH.LEFT
        return p

    cur.vineta = _vineta_upd

    def _tabla_upd(titulo, filas, anchos):
        cur.clon(PROTO['tbl_lbl'], 'Tabla 0')
        cur.clon(PROTO['tbl_tit'], titulo)
        cur.antes.addprevious(nueva_tabla(filas, anchos))
        cur.clon(PROTO['nota'], 'Nota. Elaboración propia.')

    def _figura_upd(png: Path, pie: str, hueco: str = ''):
        p = cur.clon(PROTO['nota'], ' ')
        p.alignment = WD_ALIGN_PARAGRAPH.CENTER
        p.paragraph_format.keep_with_next = True
        p.paragraph_format.line_spacing = 1.0
        if png.exists():
            p.add_run().add_picture(str(png), width=Cm(11.5 if png.name.startswith(('EF-', '1')) and not png.name.startswith(('16', '19')) else 15.5))
        else:
            r = p.add_run(f'[INSERTAR CAPTURA: {png.name} · {hueco}]')
            r.bold = True
            r.font.color.rgb = RGBColor(0xB0, 0x20, 0x20)
            r.font.size = Pt(11)
            FALTAN.append(png.name)
        cur.clon(PROTO['fig'], f'Figura 0. {pie} Fuente: Elaboración propia.')

    cur.tabla = _tabla_upd
    cur.figura = _figura_upd

cur.h1('XXVI. OPERACIÓN DEL SISTEMA')
cur.normal('Este capítulo cubre los puntos 28 a 34 de la rúbrica. El sistema está finalizado en v0.9.0, desplegado y operado como servicio.')

md = INFORME.read_text(encoding='utf8')
md = md[md.index('## 28.'):]
# Los puntos 28-34 son los apartados 26.1-26.7 del informe: las citas «ver 32.3»
# del Markdown se traducen a la numeración del documento.
md = re.sub(r'\b(apartados?|ver|véase|secci[oó]n(?:es)?)(\s+)(\*\*)?(2[89]|3[0-4])(?:\.(\d+))?\b',
            lambda m: f'{m[1]}{m[2]}{m[3] or ""}26.{int(m[4]) - 27}' + (f'.{m[5]}' if m[5] else ''), md)
CON_MARCAS = '@@FIGURA:' in md  # el Markdown coloca él mismo sus figuras
titulo_tabla = ''  # @@TABLA:...@@ da a la tabla siguiente un titulo distinto del subapartado
lineas, i, dg, seccion, sub = md.split('\n'), 0, 0, '', ''

FIGURAS = {
    '29': [('EF-01-salud.png', 'Monitoreo activo: /api/salud responde 200 OK.'),
           ('24-betterstack-uptime-prod.png', 'Monitor externo de Better Stack sobre /api/salud en estado Up, 24 de noviembre de 2026.'),
           ('27-betterstack-status-page.png', 'Página pública de estado del servicio, vista sin iniciar sesión, 24 de noviembre de 2026.')],
    '30': [('EF-02-bitacora.png', 'Bitácora de operación con los tres niveles de evento.'),
           ('EF-03-alertas-fefo.png', 'Alertas de vencimiento y control FEFO.'),
           ('21-resend-api-logs-200.png', 'Registro de la API de Resend: cuatro llamadas POST /emails con estado 200.'),
           ('25-sentry-observabilidad-prod.png', 'Sentry en producción: error controlado del portal y excepciones reales de la API.'),
           ('28-sentry-alerta-correo-prod.png', 'Alerta automática de Sentry recibida por correo 27 segundos después del error, 24 de noviembre de 2026.'),
           ('26-posthog-eventos-prod.png', 'PostHog en producción: vistas de página con identificador anónimo.')],
    '33': [('EF-07-catalogo.png', 'Catálogo público.'),
           ('EF-08-checkout.png', 'Checkout del portal del cliente.'),
           ('EF-09-pos.png', 'Punto de venta visual.'),
           ('EF-10-asistente-importador.png', 'Asistente con importador de Excel y CSV.'),
           ('EF-11-openapi.png', 'Documentación OpenAPI (captura previa; contrato vigente 0.9.0).'),
           ('22-avatar-google-oauth-prod.png', 'Foto de la cuenta de Google en producción, con la consola sin errores.'),
           ('23-avatar-persistente-prod.png', 'Foto propia conservada tras recargar la página en producción.')],
}
TITULOS = {'28': 'Correcciones al APF3', '29': 'Indicadores, umbrales y segmentación', '30': 'Eventos de operación',
           '31': 'Gestión de incidentes', '32': 'Continuidad y simulacro de recuperación',
           '33': 'Resultados y requerimientos', '34': 'Recomendaciones'}
DIAGRAMAS = ['Monitoreo activo y pasivo.', 'Flujo de atención de incidentes en diez etapas.']


def limpia(t: str) -> str:
    t = re.sub(r'\[([^\]]+)\]\([^)]+\)', r'\1', t)
    return re.sub(r'(?<!\*)\*(?!\*)([^*]+?)\*(?!\*)', r'\1', t).strip()


def cierra_seccion() -> None:
    if CON_MARCAS:
        return
    for png, pie in FIGURAS.get(seccion, []):
        cur.figura(EVID / png, pie)


def marca_figura(linea: str) -> None:
    """@@FIGURA:a.png,b.png|Pie.@@ → la primera imagen que exista en EVID."""
    archivos, pie = linea.strip()[len('@@FIGURA:'):-2].split('|', 1)
    candidatos = [EVID / a.strip() for a in archivos.split(',') if a.strip()]
    cur.figura(next((c for c in candidatos if c.exists()), candidatos[0]), limpia(pie))


def correos() -> None:
    cur.h3('26.6.4. Correos transaccionales verificados en producción')
    cur.normal('El 23 de noviembre de 2026 se ejecutaron contra producción los flujos de registro, recuperación de contraseña y compra. Resend informó como entregados los cuatro mensajes: confirmación de correo, bienvenida, recuperación y pedido registrado. Entregado no equivale a visible: Gmail dejó la bienvenida y el pedido en Recibidos y envió a Spam la confirmación y la recuperación, los dos mensajes cuyo enlace es imprescindible. Sin un dominio verificado, el remitente compartido onboarding@resend.dev solo entrega al titular de la cuenta; habilitar el envío a clientes exige verificar un dominio propio.')
    for png, pie, hueco in (
        ('12-resend-recuperacion-prod.png', 'Solicitud de recuperación de contraseña en producción.', ''),
        ('13-resend-bienvenida-prod.png', 'Alta de cuenta en producción, que dispara la bienvenida.', ''),
        ('14-resend-compra-prod.png', 'Pedido registrado en producción con su boleta.', ''),
        ('15-admin-eventos-resend-ok.png', 'Bitácora de producción: cuatro envíos registrados, sin advertencias ni errores.', '/admin/eventos en producción'),
        ('16-resend-dashboard-delivered.png', 'Panel de Resend con los cuatro envíos en estado Delivered.', 'https://resend.com/emails'),
        ('17-gmail-pedido.png', 'Correo de pedido registrado, abierto en Gmail.', 'correo del pedido'),
        ('18-gmail-bienvenida.png', 'Correo de bienvenida, abierto en Gmail.', 'correo de bienvenida'),
        ('19-gmail-recibidos.png', 'Bienvenida y pedido en la bandeja de Recibidos.', 'bandeja de Gmail'),
        ('20-gmail-spam-enlaces.png', 'Confirmación y recuperación clasificadas como Spam.', 'carpeta Spam'),
    ):
        cur.figura(EVID / png, pie, hueco)


while i < len(lineas):
    l = lineas[i]
    if l.startswith('## '):
        cierra_seccion()
        seccion, sub = l[3:5], ''
        cur.h2(f'26.{int(seccion) - 27}. ' + limpia(re.sub(r'^\d+\. ', '', l[3:])).replace('`', '') + f' (punto {seccion})')
    elif l.startswith('###'):
        sub = re.sub(r'^\d\d\.\d\. ', '', limpia(l.lstrip('# '))).replace('`', '')
        cur.h3(re.sub(r'^(\d\d)\.(\d)\.', lambda m: f'26.{int(m[1]) - 27}.{m[2]}.', limpia(l.lstrip('# '))))
    elif l.startswith('@@FIGURA:'):
        marca_figura(l)
    elif l.startswith('@@TABLA:'):
        titulo_tabla = limpia(l.strip()[len('@@TABLA:'):-2])  # titulo propio de la tabla siguiente
    elif l.startswith('@@CORREOS@@'):
        correos()
    elif l.startswith('```mermaid'):
        while not lineas[i + 1].startswith('```'):
            i += 1
        i += 1
        dg += 1
        cur.figura(EVID / f'DG-0{dg}.png', DIAGRAMAS[dg - 1])
    elif l.startswith('|'):
        filas = []
        while i < len(lineas) and lineas[i].startswith('|'):
            c = [limpia(x) for x in re.split(r'(?<!\\)\|', lineas[i].strip())[1:-1]]
            if not all(re.fullmatch(r':?-+:?', x) for x in c):
                filas.append(c)
            i += 1
        i -= 1
        # Peso de cada columna por su texto más largo, pero nunca más estrecha que su
        # palabra más larga: si no, «Preventivo» se parte en «Preventiv / o».
        largo = [max(18, min(40, max(len(f[k]) for f in filas)),
                     int(1.9 * min(14, max((len(w) for f in filas for w in f[k].split()), default=0))))
                 for k in range(len(filas[0]))]
        cur.tabla(titulo_tabla or sub or TITULOS[seccion], filas, [9070 * x // sum(largo) for x in largo])
        titulo_tabla = ''
    elif l.startswith('!['):
        pass  # las figuras se insertan al cerrar cada seccion
    elif re.match(r'^(- |\d+\. )', l):
        cur.vineta(limpia(re.sub(r'^(- |\d+\. )', '', l)))
    elif l.strip() and not l.startswith('---'):
        cur.normal(limpia(l.lstrip('> ')))
    i += 1
cierra_seccion()

if not MODO_ACTUALIZAR:
    # ------------------------------------------------ anexos
    # Anexo A: una foto por hallazgo. La Tabla 1 remite a ellas por numero, asi que
    # se numeran en el orden de los hallazgos. (hallazgo -> indice de la foto)
    REPRESENTA = [1194, 1186, 1146, 1161, 1179, 1207, 1144, 1167]
    ancla = B[1210]
    assert not par(1209).text.strip()
    B[1209].getparent().remove(B[1209])  # salto de pagina que precedia al anexo B
    for i in range(1143, 1209):
        if i not in REPRESENTA and i - 1 not in REPRESENTA:
            B[i].getparent().remove(B[i])
    for n, i in enumerate(REPRESENTA, 1):
        h = f'H-0{n}'
        pie = par(i + 1).text
        assert h in pie and B[i].findall('.//' + qn('a:blip')), f'{h}: {pie[:60]}'
        texto = re.sub(r'^Figura A\.\d+\.\s*', '', pie).split('Fuente:')[0].strip().rstrip('.')
        fijar(par(i + 1), f'Figura A.{n}. {texto}. Fuente: Registro fotográfico propio. Hallazgo: {h}.')
        ancla.addprevious(B[i])
        ancla.addprevious(B[i + 1])
        for k in (i, i + 1):
            par(k).paragraph_format.page_break_before = False
        par(i).paragraph_format.keep_with_next = True
        par(i + 1).paragraph_format.keep_with_next = False
        celda(1, n, 2, 'A.', f'Figura A.{n}')
        assert Table(T[1], d._body).rows[n].cells[0].text == h
    poner(1141, 'Registro fotográfico', par(1141).text + ' Se conserva una fotografía representativa por hallazgo (H-01 a H-08).')

    # Anexo B: el pie afirmaba que bastaba la configuracion; lo contradice 26.7.3.
    # Solo el tramo en cursiva, para no perder el formato del pie.
    pie_b3 = [r for r in par(1220).runs if 'sin modificar el código' in r.text]
    assert len(pie_b3) == 1, 'el pie de la Figura B.3 no es el esperado'
    pie_b3[0].text = pie_b3[0].text.replace('la integración conmuta entre modo simulado y modo API mediante configuración, sin modificar el código.', 'la configuración selecciona el modo simulado o API; emitir ante la SUNAT exige además lo indicado en 26.7.3.')

    # Anexo C: C.3 repite la Figura 23 y C.6 y C.7 se ven en el capitulo XXVI.
    for i in (*range(1239, 1242), *range(1247, 1255)):
        B[i].getparent().remove(B[i])
    B[1246].addnext(B[1255])  # el pie de C.5 estaba separado de su imagen
    fijar(par(1242), par(1242).text.replace('C.4', 'C.3'))
    fijar(par(1244), par(1244).text.replace('C.4', 'C.3'))
    fijar(par(1245), par(1245).text.replace('C.5', 'C.4'))
    fijar(par(1255), par(1255).text.replace('C.5', 'C.4'))
    celda(77, 1, 2, 'Figuras 23, 43 y C.3', 'CERRADA. Figuras 23 y 43 recapturadas (500/209); corte final v0.9.0: 526 pruebas de backend (1 764 aserciones) y 217 de frontend (743 en total); la C.3, duplicada, se retiró. Evidencia: CRT-39 a CRT-44')
    celda(104, 1, 2, 'Cumplida', 'Cumplida: figuras 23 y 43 recapturadas')
    for tabla in d.tables:
        for fila in tabla.rows:
            for c in fila.cells:
                for q in c.paragraphs:
                    if 'Figura 43 · Anexo C' in q.text:
                        fijar(q, q.text.replace('Figura 43 · Anexo C', 'Figuras 23 y 43'))

    # Anexo D: solo lo que no muestra ya el capitulo XXVI.
    QUEDAN = [(1267, 1269), (1270, 1272), (1273, 1275), (1286, 1289)]
    guardar = {i for a, b in QUEDAN for i in range(a, b + 1)}
    for i in range(1258, 1294):
        if i not in guardar:
            B[i].getparent().remove(B[i])
    for n, (a, b) in enumerate(QUEDAN, 1):
        fijar(par(a), re.sub(r'^D\.\d+', f'D.{n}', par(a).text))
        for i in range(a, b + 1):
            if par(i).text.startswith('Figura D.'):
                fijar(par(i), re.sub(r'^Figura D\.\d+', f'Figura D.{n}', par(i).text))
    poner(1257, 'Capturas tomadas', 'Cuatro vistas que completan las del capítulo XXVI, donde están las de la versión final v0.9.0: catálogo, checkout, punto de venta, bitácora, alertas, asistente y OpenAPI. Se tomaron durante el desarrollo sobre la base real. El resto vive en docs/evidencias/ del repositorio.')

# ------------------------------------------------ maquetacion compacta
TOPE, ANCHO = int(Cm(6.9)), int(Cm(13))
TOPE_ALTA, ANCHO_ALTA = int(Cm(9.5)), int(Cm(16))  # todo el ancho de la caja de texto
# Figuras densas del capitulo XXVI (S18-06 en adelante y diagramas DG-05+: tablero, Better
# Stack, PostHog, Gmail, incidentes, respaldo, conmutacion): con el tope general de 6,9 cm de alto su texto no se lee. Se reconocen
# por el contenido de la imagen, no por su nombre, que Word no conserva.
ALTAS = {hashlib.sha1(f.read_bytes()).hexdigest() for f in EVID.glob('*.png')
         if re.match(r'S18-(0[6-9]|1\d)-|DG-0[5-9]-', f.name)}


def es_alta(dibujo) -> bool:
    for b in dibujo.iter(qn('a:blip')):
        parte = d.part.related_parts.get(b.get(qn('r:embed')))
        if parte is not None and hashlib.sha1(parte.blob).hexdigest() in ALTAS:
            return True
    return False


for e in d.element.body.iter(qn('w:drawing')):
    ext = e.findall('.//' + qn('wp:extent'))
    if not ext:
        continue
    cx, cy = int(ext[0].get('cx')), int(ext[0].get('cy'))
    alta = es_alta(e)
    if alta:  # se amplia hasta el tope, no solo se reduce
        k = min(TOPE_ALTA / cy, ANCHO_ALTA / cx)
    else:
        k = min(1, TOPE / cy, ANCHO / cx)
    if k != 1:
        for x in ext + e.findall('.//' + qn('a:ext')):
            if x.get('cx'):
                x.set('cx', str(int(cx * k)))
                x.set('cy', str(int(cy * k)))
PORTADA = set(B[:20])
for e in list(d.element.body):
    if e.tag != qn('w:p') or e in PORTADA:
        continue
    if e.findall('.//' + qn('a:blip')):
        # Al encoger, las que ocupaban todo el ancho quedaban a la izquierda.
        Paragraph(e, d._body).alignment = WD_ALIGN_PARAGRAPH.CENTER
        Paragraph(e, d._body).paragraph_format.first_line_indent = Cm(0)
        Paragraph(e, d._body).paragraph_format.left_indent = Cm(0)
    sp = e.find(qn('w:pPr') + '/' + qn('w:spacing'))
    if sp is None:
        continue
    if (sp.get(qn('w:line')) or '').isdigit() and int(sp.get(qn('w:line'))) > 250:
        sp.set(qn('w:line'), '250')
    for lado, tope in (('w:after', 60), ('w:before', 140)):
        if int(sp.get(qn(lado)) or 0) > tope and Paragraph(e, d._body).style.name != 'Heading 1':
            sp.set(qn(lado), str(tope))

# Un titulo no se queda solo al pie de la pagina.
for e in d.element.body.iter(qn('w:p')):
    q = Paragraph(e, d._body)
    if re.match(r'26\.\d', q.text) and q.style.name.startswith('Heading'):
        q.paragraph_format.keep_with_next = True

# Indice a dos niveles: el tercero ocupaba dos paginas.
for it in d.element.body.iter(qn('w:instrText')):
    if 'TOC' in (it.text or ''):
        it.text = re.sub(r'"1-\d"', '"1-2"', it.text)
# Las celdas heredan un margen vertical amplio que alarga todas las tablas.
for mar in d.element.body.iter(qn('w:tcMar')):
    for lado in ('w:top', 'w:bottom'):
        m = mar.find(qn(lado))
        if m is not None and int(m.get(qn('w:w'))) > 30:
            m.set(qn('w:w'), '30')
for sp in d.element.body.iter(qn('w:spacing')):
    if sp.getparent().getparent().getparent().tag == qn('w:tc') and (sp.get(qn('w:line')) or '').isdigit() and int(sp.get(qn('w:line'))) > 240:
        sp.set(qn('w:line'), '240')

# ------------------------------------------------ renumeracion
# Las referencias cruzadas del APF3 apuntan solo a tablas <= 62 y figuras <= 60,
# anteriores a todo lo retirado: basta renumerar los rotulos.
nt = nf = 0
for e in list(d.element.body):
    if e.tag != qn('w:p'):
        continue
    p = Paragraph(e, d._body)
    if re.fullmatch(r'Tabla \d+', p.text.strip()):
        nt += 1
        fijar(p, f'Tabla {nt}')
        p.paragraph_format.keep_with_next = True
        sig = e.getnext()
        if sig is not None and sig.tag == qn('w:p'):
            Paragraph(sig, d._body).paragraph_format.keep_with_next = True
    elif re.match(r'Figura \d+\. ', p.text.strip()):
        nf += 1
        if not p.text.strip().startswith(f'Figura {nf}.'):
            fijar(p, re.sub(r'^\s*Figura \d+', f'Figura {nf}', p.text))

# Citas «Tabla 25», «Figuras 23 y 43» del texto heredado: del número de partida al
# nuevo. El capítulo XXVI se escribe ya con la numeración final (o cita el APF3), así
# que no se toca. Una cita a algo retirado se informa para corregirla en coherencia.json.
EQUIV = {'T': {}, 'F': {}}
for e, (k, viejo) in ROTULO_ORIGINAL.items():
    if e.getparent() is not None and (nuevo := _numero_rotulo(e)) and nuevo[0] == k:
        EQUIV[k][viejo] = nuevo[1]
RETIRADOS = {k: {v for (kk, v) in ROTULO_ORIGINAL.values() if kk == k} - set(EQUIV[k]) for k in 'TF'}
CITAS_ROTAS = []
if any(EQUIV[k].get(v, v) != v for k in 'TF' for v in EQUIV[k]) or any(RETIRADOS.values()):
    # «Tablas 33 y 34 del APF1» cita la numeración de otro documento: no se toca.
    CITA = re.compile(r'\b(Tablas?|Figuras?)(\s+)(\d+(?:\s*(?:,|y|a|–|-)\s*\d+)*)(?![\d.,]*\d)(?!\s+del\s+(?:informe\s+)?APF)')

    def _renumera(m):
        k = m[1][0]

        def num(x):
            v = int(x[0])
            if v in RETIRADOS[k]:
                CITAS_ROTAS.append(f'{m[1]} {v}')
            return str(EQUIV[k].get(v, v))
        return m[1] + m[2] + re.sub(r'\d+', num, m[3])

    cuerpo = list(d.element.body)
    i26 = next(i for i, e in enumerate(cuerpo) if e.tag == qn('w:p') and Paragraph(e, d._body).text.strip() == 'XXVI. OPERACIÓN DEL SISTEMA')
    i27 = next(i for i, e in enumerate(cuerpo) if e.tag == qn('w:p') and Paragraph(e, d._body).text.strip() == 'XXVII. CONCLUSIONES')
    for n_e, e in enumerate(cuerpo):
        if i26 <= n_e < i27:
            continue
        ps = [Paragraph(e, d._body)] if e.tag == qn('w:p') else [q for r in Table(e, d._body).rows for c in r.cells for q in c.paragraphs] if e.tag == qn('w:tbl') else []
        for q in ps:
            rot = _numero_rotulo(q._p)
            if (q.style.name or '').lower().startswith('toc') or (rot and rot[0] == 'T'):
                continue
            if rot:  # pie de figura: solo las citas que siguen a su propio «Figura n.»
                cabeza, resto = re.match(r'(\s*Figura \d+\.)(.*)', q.text, re.S).groups()
                nuevo_t = cabeza + CITA.sub(_renumera, resto)
            else:
                nuevo_t = CITA.sub(_renumera, q.text)
            if nuevo_t != q.text:
                fijar(q, nuevo_t)

# Las imagenes añadidas reciben de python-docx un id que puede repetirse, y Word
# da por dañado un documento con dos docPr iguales.
for n, e in enumerate(d.element.body.iter(qn('wp:docPr')), 1):
    e.set('id', str(n))

d.core_properties.title = 'Proyecto Final - Sistema Web de Gestión y Control para la Botica San Juan'
d.core_properties.comments = 'Curso Integrador II: Sistemas - UTP'

# ------------------------------------------------ comprobaciones finales
textos = [p.text for p in d.paragraphs if not (p.style.name or '').startswith('toc')]
textos += [c.text for t in d.tables for r in t.rows for c in r.cells]
for t in textos:
    assert not RUC.search(t), 'queda un RUC en el texto'
    for frase in ('se encuentra en ejecución', '(en ejecución)', 'todavía en desarrollo', '198 pruebas', 'En entrega', '{{', 'Planificado', 'v0.8.0', '709 en total', '61 migraciones', 'pendiente de prueba de carga', 'Pendiente de automatización'):
        assert frase not in t, f'queda {frase!r}: {t[:90]}'

# Lo retirado sale tambien del paquete: python-docx conserva la imagen aunque ya
# nadie la muestre, y seguiria dentro del archivo con los datos sin tapar.
xml = d.element.xml
for rid, rel in list(d.part.rels.items()):
    if rel.reltype.endswith('/image') and f'"{rid}"' not in xml:
        del d.part.rels[rid]

d.save(str(salida))
print(f'{salida.name}: {nt} tablas, {nf} figuras; capturas pendientes: {FALTAN or "ninguna"}')
if MODO_ACTUALIZAR:
    print(f'síntesis: {len(SINTESIS)} operaciones · coherencia sin aplicar: {SIN_APLICAR or "ninguna"}')
print(f'citas a tablas o figuras retiradas: {sorted(set(CITAS_ROTAS)) or "ninguna"}')
