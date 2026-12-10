"""Validación de integridad de imagen y conversión al estándar del catálogo.

Mismo resultado que OptimizadorImagenProducto/EstandarizadorImagenProducto del
backend: WebP de 600x600 px, producto centrado sin recortar (object-contain)
sobre fondo blanco y menos de 80 KB.
"""
from __future__ import annotations

import io
from dataclasses import dataclass

from PIL import Image, ImageOps, ImageStat, UnidentifiedImageError

import config

FORMATOS_ACEPTADOS = {"JPEG": "image/jpeg", "PNG": "image/png", "WEBP": "image/webp"}
CALIDADES = (85, 80, 75, 70, 65, 60, 55, 50, 45, 40)


class ImagenRechazada(Exception):
    """La imagen no sirve como foto de producto; el mensaje dice por qué."""


@dataclass
class ImagenConvertida:
    webp: bytes
    mime_origen: str
    ancho_origen: int
    alto_origen: int


def validar(binario: bytes) -> tuple[Image.Image, str]:
    """Abre la imagen y comprueba formato REAL (no el que dice la URL), tamaño y contenido."""
    if len(binario) < 1024:
        raise ImagenRechazada("archivo demasiado pequeño")
    try:
        with Image.open(io.BytesIO(binario)) as prueba:
            prueba.verify()  # detecta archivos truncados o dañados
        imagen = Image.open(io.BytesIO(binario))
        imagen.load()
    except (UnidentifiedImageError, OSError, SyntaxError) as e:
        raise ImagenRechazada(f"imagen dañada o ilegible ({e.__class__.__name__})") from e

    mime = FORMATOS_ACEPTADOS.get(imagen.format or "")
    if not mime:
        raise ImagenRechazada(f"formato no aceptado ({imagen.format})")

    ancho, alto = imagen.size
    if ancho < config.LADO_MINIMO_ORIGEN or alto < config.LADO_MINIMO_ORIGEN:
        raise ImagenRechazada(f"muy pequeña ({ancho}x{alto}, mínimo {config.LADO_MINIMO_ORIGEN}x{config.LADO_MINIMO_ORIGEN})")

    proporcion = max(ancho, alto) / min(ancho, alto)
    if proporcion > 3:
        raise ImagenRechazada(f"proporción de banner ({ancho}x{alto})")

    # Un marcador de «sin imagen» suele ser casi de un solo color.
    gris = ImageOps.exif_transpose(imagen).convert("L").resize((64, 64))
    if ImageStat.Stat(gris).stddev[0] < 6:
        raise ImagenRechazada("imagen casi uniforme (posible marcador)")

    return imagen, mime


def a_webp_catalogo(binario: bytes) -> ImagenConvertida:
    imagen, mime = validar(binario)
    ancho, alto = imagen.size
    imagen = ImageOps.exif_transpose(imagen)

    # Transparencias sobre blanco, como el estandarizador del backend.
    if imagen.mode in ("RGBA", "LA", "P"):
        rgba = imagen.convert("RGBA")
        fondo = Image.new("RGBA", rgba.size, (255, 255, 255, 255))
        fondo.alpha_composite(rgba)
        imagen = fondo
    imagen = imagen.convert("RGB")

    lado = config.LADO_WEBP
    for lado_actual in (lado, 520, 440, 360):
        copia = ImageOps.contain(imagen, (lado_actual, lado_actual), Image.Resampling.LANCZOS)
        lienzo = Image.new("RGB", (lado, lado), (255, 255, 255))
        lienzo.paste(copia, ((lado - copia.width) // 2, (lado - copia.height) // 2))
        for calidad in CALIDADES:
            salida = io.BytesIO()
            lienzo.save(salida, "WEBP", quality=calidad, method=6)
            datos = salida.getvalue()
            if len(datos) <= config.BYTES_MAXIMOS_WEBP:
                return ImagenConvertida(datos, mime, ancho, alto)
    raise ImagenRechazada("no baja de 80 KB en WebP")
