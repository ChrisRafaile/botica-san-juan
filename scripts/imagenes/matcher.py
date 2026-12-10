"""Emparejamiento estricto de fotos con productos pendientes.

Reglas (nunca se inventa una coincidencia):
- EAN exacto y válido contra UN solo producto pendiente.
- Sin EAN: nombre + concentración + laboratorio, y solo si el resultado es único.
- Si el texto de la fuente (título UPCitemdb, nombre del manifiesto) no
  confirma la marca o el principio activo, el par se descarta.
"""
from __future__ import annotations

import re
import unicodedata
from dataclasses import dataclass

import validator

# Palabras que no identifican un producto.
VACIAS = {
    "X", "TAB", "TABS", "TABLETA", "TABLETAS", "CAP", "CAPS", "CAPSULA", "CAPSULAS", "CAJA", "CJA", "CJ",
    "UND", "UNID", "UNIDAD", "UNIDADES", "FCO", "FRASCO", "SOBRE", "SOBRES", "SAC", "SACHET", "AMP", "AMPOLLA",
    "JBE", "JRB", "JARABE", "SUSP", "SUSPENSION", "CREMA", "CRE", "GEL", "SPRAY", "GOTAS", "GOT", "ML", "MG",
    "GR", "G", "MCG", "DE", "LA", "EL", "CON", "Y", "PARA", "PORT", "PORTUGAL", "BLISTER", "BLIS", "IQ",
    "ADULTO", "ADULTOS", "NINOS", "INFANTIL", "BEBE", "ORAL", "TOPICO", "SOL", "SOLUCION", "COMP", "GRAGEAS",
}


def normalizar(texto: str | None) -> str:
    t = unicodedata.normalize("NFKD", texto or "").encode("ascii", "ignore").decode()
    return re.sub(r"[^A-Z0-9]+", " ", t.upper()).strip()


def palabras_clave(nombre: str) -> list[str]:
    """Marca / principio activo: palabras alfabéticas de 4+ letras que no son de presentación."""
    return [p for p in normalizar(nombre).split() if len(p) >= 4 and p.isalpha() and p not in VACIAS]


def numeros_concentracion(texto: str | None) -> set[str]:
    """«500MG», «0.5 mg», «120 MG» → {'500'}, {'0.5'}, {'120'}."""
    t = (texto or "").upper().replace(",", ".")
    return set(re.findall(r"(\d+(?:\.\d+)?)\s*(?:MG|MCG|G|GR|ML|%|UI)", t))


@dataclass
class Veredicto:
    confianza: str  # alta | media | descartada
    motivo: str


def confirmar_texto(producto: dict, texto_fuente: str) -> Veredicto:
    """¿El texto de la fuente describe este producto?"""
    fuente = normalizar(texto_fuente)
    claves = palabras_clave(producto["nombre"])
    if not claves:
        return Veredicto("descartada", "el nombre del producto no tiene marca o principio activo reconocible")

    presentes = [c for c in claves if re.search(rf"\b{c}\b", fuente)]
    if claves[0] not in presentes:
        return Veredicto("descartada", f"la fuente no menciona «{claves[0]}»")

    conc_prod = numeros_concentracion(producto.get("concentracion")) | numeros_concentracion(producto["nombre"])
    conc_fuente = numeros_concentracion(texto_fuente)
    if conc_prod and conc_fuente and not (conc_prod & conc_fuente):
        return Veredicto("descartada", f"concentración distinta ({sorted(conc_prod)} vs {sorted(conc_fuente)})")
    if conc_prod and conc_prod & conc_fuente:
        return Veredicto("alta", f"marca «{claves[0]}» y concentración coinciden")
    if not conc_prod:
        return Veredicto("alta" if len(presentes) >= min(2, len(claves)) else "media", f"marca «{claves[0]}» coincide")
    return Veredicto("media", f"marca «{claves[0]}» coincide; la fuente no indica concentración")


class Emparejador:
    def __init__(self, pendientes: list[dict]):
        self.pendientes = pendientes
        self.por_id = {int(p["id"]): p for p in pendientes}
        self.por_ean: dict[str, list[dict]] = {}
        for p in pendientes:
            codigo = validator.limpiar(p.get("codigo_barras"))
            if validator.clasificar(codigo) in ("ean13", "ean8"):
                self.por_ean.setdefault(codigo, []).append(p)

    def por_codigo(self, codigo: str) -> tuple[dict | None, str]:
        codigo = validator.limpiar(codigo)
        tipo = validator.clasificar(codigo)
        if tipo not in ("ean13", "ean8"):
            return None, f"código no válido ({tipo})"
        candidatos = self.por_ean.get(codigo, [])
        if not candidatos:
            return None, "ningún producto pendiente tiene ese código"
        if len(candidatos) > 1:
            return None, f"código repetido en {len(candidatos)} productos"
        return candidatos[0], "EAN exacto"

    def por_texto(self, nombre: str, laboratorio: str | None = None) -> tuple[dict | None, str]:
        """Nombre + concentración + laboratorio; solo si hay UN candidato."""
        claves = palabras_clave(nombre)
        conc = numeros_concentracion(nombre)
        lab = normalizar(laboratorio)
        if not claves:
            return None, "nombre sin marca reconocible"
        candidatos = []
        for p in self.pendientes:
            texto = normalizar(p["nombre"] + " " + (p.get("concentracion") or ""))
            if not all(re.search(rf"\b{c}\b", texto) for c in claves):
                continue
            conc_p = numeros_concentracion(p["nombre"]) | numeros_concentracion(p.get("concentracion"))
            if conc and conc_p and not (conc & conc_p):
                continue
            if lab and lab not in normalizar(p.get("laboratorio")):
                continue
            candidatos.append(p)
        if len(candidatos) == 1:
            return candidatos[0], "nombre + concentración + laboratorio únicos"
        if not candidatos:
            return None, "sin producto pendiente que coincida"
        return None, f"ambiguo: {len(candidatos)} productos coinciden"
