//! Impresión de tickets en la ticketera térmica.
//!
//! Comandos expuestos al frontend (ver `src/services/impresionNativa.ts`):
//!
//! - `listar_impresoras` → colas instaladas y cuál es la predeterminada.
//! - `imprimir_ticket_termico` → arma el ticket en ESC/POS y lo manda en
//!   modo RAW, sin diálogo.
//!
//! El parámetro `impresora` explícito importa: en la botica hay dos colas
//! sobre la misma POS-80C (`TICKET METRITO` y `F_ELECT METRITO`) y la sesión
//! con la que corre el POS puede no tener predeterminada.

pub mod escpos;

#[cfg(windows)]
mod spooler_windows;

use serde::Serialize;

pub use escpos::{construir_ticket, TicketTermico};

#[derive(Debug, Clone, Serialize)]
pub struct ListaImpresoras {
    pub nombres: Vec<String>,
    pub predeterminada: Option<String>,
}

/// Nombre que verá el operador en la cola de impresión de Windows.
const NOMBRE_DOCUMENTO: &str = "Ticket Boticas San Juan";

#[tauri::command]
pub async fn listar_impresoras() -> Result<ListaImpresoras, String> {
    // El spooler puede tardar (impresoras de red caídas): fuera del hilo de
    // la ventana para que la interfaz no se congele mientras responde.
    tauri::async_runtime::spawn_blocking(listar)
        .await
        .map_err(|e| format!("No se pudo consultar las impresoras: {e}"))?
}

#[tauri::command]
pub async fn imprimir_ticket_termico(impresora: Option<String>, ticket: TicketTermico) -> Result<(), String> {
    // Se arma antes de tocar el spooler: un ticket mal formado no debe dejar
    // un trabajo vacío atascado en la cola.
    let bytes = construir_ticket(&ticket)?;
    let impresora = impresora.map(|n| n.trim().to_owned()).filter(|n| !n.is_empty());

    tauri::async_runtime::spawn_blocking(move || {
        let destino = match impresora {
            Some(nombre) => nombre,
            None => predeterminada()?.ok_or_else(|| {
                "No hay una impresora predeterminada en este equipo. Elige la ticketera en \
                 Configuración o márcala como predeterminada en Windows."
                    .to_string()
            })?,
        };
        enviar_raw(&destino, NOMBRE_DOCUMENTO, &bytes)
    })
    .await
    .map_err(|e| format!("No se pudo completar la impresión: {e}"))?
}

// ----------------------------------------------------- según el sistema

#[cfg(windows)]
fn listar() -> Result<ListaImpresoras, String> {
    Ok(ListaImpresoras {
        nombres: spooler_windows::listar_impresoras()?,
        predeterminada: spooler_windows::impresora_predeterminada(),
    })
}

#[cfg(windows)]
fn predeterminada() -> Result<Option<String>, String> {
    Ok(spooler_windows::impresora_predeterminada())
}

#[cfg(windows)]
fn enviar_raw(impresora: &str, documento: &str, bytes: &[u8]) -> Result<(), String> {
    spooler_windows::enviar_raw(impresora, documento, bytes)
}

// Fuera de Windows no hay spooler con modo RAW equivalente. Se compila igual
// para que `cargo check` y `cargo test` funcionen en cualquier equipo, pero
// cualquier intento de imprimir devuelve un error claro.

#[cfg(not(windows))]
const SOLO_WINDOWS: &str = "La impresión directa en la ticketera solo está disponible en Windows.";

#[cfg(not(windows))]
fn listar() -> Result<ListaImpresoras, String> {
    Err(SOLO_WINDOWS.into())
}

#[cfg(not(windows))]
fn predeterminada() -> Result<Option<String>, String> {
    Err(SOLO_WINDOWS.into())
}

#[cfg(not(windows))]
fn enviar_raw(_impresora: &str, _documento: &str, _bytes: &[u8]) -> Result<(), String> {
    Err(SOLO_WINDOWS.into())
}
