"""Configuración compartida del flujo de fotografías del catálogo.

Las credenciales NUNCA van en este archivo: se leen del entorno.
- NEON_DATABASE_URL: cadena de conexión (host directo, sin -pooler).
- R2_*: las mismas variables que usa Laravel (config/filesystems.php).
"""
from __future__ import annotations

import os
from pathlib import Path

RAIZ = Path(__file__).resolve().parents[2]
STORAGE = RAIZ / "storage"
REPORTES = STORAGE / "reportes_fotografias"
PREVIEW = STORAGE / "preview_fotos"
CATALOGOS = STORAGE / "catalogos_fotografias"

# Marcador histórico de "sin foto" (PoblarImagenesProductos::IMAGEN_RESPALDO_DEFECTO).
IMAGEN_RESPALDO = "images/default_image.png"

# Estándar del catálogo (OptimizadorImagenProducto / EstandarizadorImagenProducto).
LADO_WEBP = 600
LADO_MINIMO_ORIGEN = 250
BYTES_MAXIMOS_WEBP = 80 * 1024
CARPETA_BUCKET = "productos"


def url_base_de_datos() -> str:
    url = os.environ.get("NEON_DATABASE_URL", "").strip()
    if not url:
        raise SystemExit("Falta NEON_DATABASE_URL en el entorno.")
    if "-pooler" in url:
        raise SystemExit("Usa el host directo de Neon (sin -pooler).")
    return url


def conectar(solo_lectura: bool = True):
    """Abre la conexión. Por defecto la sesión no puede escribir."""
    import psycopg2

    opciones = "-c default_transaction_read_only=on" if solo_lectura else ""
    conexion = psycopg2.connect(url_base_de_datos(), options=opciones)
    conexion.set_session(readonly=solo_lectura)
    return conexion
