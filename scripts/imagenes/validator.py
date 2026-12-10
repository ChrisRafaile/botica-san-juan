"""Validación de códigos de barras (EAN-13 / EAN-8)."""
from __future__ import annotations

import re


def limpiar(codigo: str | None) -> str:
    return re.sub(r"\s+", "", codigo or "")


def digito_control_ean(cuerpo: str) -> int:
    """Dígito de control GS1 para EAN-8/EAN-13 (cuerpo sin el último dígito)."""
    total = 0
    for i, c in enumerate(reversed(cuerpo)):
        total += int(c) * (3 if i % 2 == 0 else 1)
    return (10 - total % 10) % 10


def es_ean13_valido(codigo: str | None) -> bool:
    c = limpiar(codigo)
    return bool(re.fullmatch(r"\d{13}", c)) and digito_control_ean(c[:12]) == int(c[12])


def es_ean8_valido(codigo: str | None) -> bool:
    c = limpiar(codigo)
    return bool(re.fullmatch(r"\d{8}", c)) and digito_control_ean(c[:7]) == int(c[7])


def clasificar(codigo: str | None) -> str:
    """ean13 | ean8 | sin_codigo | ean13_digito_invalido | ean8_digito_invalido | formato_no_ean"""
    c = limpiar(codigo)
    if not c:
        return "sin_codigo"
    if re.fullmatch(r"\d{13}", c):
        return "ean13" if es_ean13_valido(c) else "ean13_digito_invalido"
    if re.fullmatch(r"\d{8}", c):
        return "ean8" if es_ean8_valido(c) else "ean8_digito_invalido"
    return "formato_no_ean"
