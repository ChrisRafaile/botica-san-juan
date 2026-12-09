//! Aplicación de escritorio del POS de Boticas San Juan.
//!
//! La interfaz es la misma aplicación Vue del portal web; lo único que el
//! escritorio añade es lo que un navegador no puede hacer: mandar el ticket a
//! la ticketera térmica en bytes ESC/POS, sin diálogo de impresión y sin que
//! el controlador lo convierta en una imagen de página A4; y guardar las
//! exportaciones del contador en una carpeta ordenada por mes.

pub mod contabilidad;
pub mod impresion;

#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    tauri::Builder::default()
        .invoke_handler(tauri::generate_handler![
            impresion::listar_impresoras,
            impresion::imprimir_ticket_termico,
            contabilidad::guardar_exportacion_contable,
            contabilidad::estado_exportacion_contable,
            contabilidad::abrir_carpeta_contable,
            contabilidad::mostrar_en_explorador,
        ])
        .run(tauri::generate_context!())
        .expect("no se pudo iniciar la aplicación de escritorio");
}
