//! Acceso al spooler de Windows (winspool) para mandar bytes en modo RAW.
//!
//! Con el tipo de datos "RAW" el controlador no interpreta nada: los bytes
//! ESC/POS llegan tal cual a la POS-80C. Es lo que permite el corte de papel,
//! el QR nativo y la letra de la propia impresora, en vez de una página
//! rasterizada que el controlador recorta como puede.

use std::ffi::c_void;
use std::io;
use std::ptr::{null, null_mut};

use windows_sys::Win32::Foundation::{GetLastError, ERROR_INSUFFICIENT_BUFFER, HANDLE};
use windows_sys::Win32::Graphics::Printing::{
    ClosePrinter, EndDocPrinter, EndPagePrinter, EnumPrintersW, GetDefaultPrinterW, OpenPrinterW, StartDocPrinterW,
    StartPagePrinter, WritePrinter, DOC_INFO_1W, PRINTER_ENUM_CONNECTIONS, PRINTER_ENUM_LOCAL,
    PRINTER_INFO_4W,
};

fn a_ancho(texto: &str) -> Vec<u16> {
    texto.encode_utf16().chain(std::iter::once(0)).collect()
}

/// Lee una cadena UTF-16 terminada en nulo que pertenece al spooler.
///
/// # Safety
/// `ptr` debe ser nulo o apuntar a una cadena válida terminada en 0.
unsafe fn desde_ancho(ptr: *const u16) -> Option<String> {
    if ptr.is_null() {
        return None;
    }
    let mut largo = 0usize;
    while *ptr.add(largo) != 0 {
        largo += 1;
    }
    Some(String::from_utf16_lossy(std::slice::from_raw_parts(ptr, largo)))
}

fn ultimo_error() -> String {
    io::Error::last_os_error().to_string()
}

/// Colas locales y conectadas (las compartidas por red también cuentan:
/// en una botica con dos cajas la ticketera puede estar en el otro equipo).
pub fn listar_impresoras() -> Result<Vec<String>, String> {
    let banderas = PRINTER_ENUM_LOCAL | PRINTER_ENUM_CONNECTIONS;
    let mut necesarios = 0u32;
    let mut devueltos = 0u32;

    // Primera llamada solo para saber el tamaño del búfer.
    unsafe {
        EnumPrintersW(banderas, null(), 4, null_mut(), 0, &mut necesarios, &mut devueltos);
    }
    if necesarios == 0 {
        // Sin impresoras instaladas: no es un error, es una lista vacía.
        return Ok(Vec::new());
    }

    // Se reserva en u64 para que el búfer quede alineado a 8 bytes, que es
    // lo que exigen las estructuras PRINTER_INFO_4W que el spooler escribe.
    let mut bufer = vec![0u64; (necesarios as usize).div_ceil(8)];
    let ok = unsafe {
        EnumPrintersW(
            banderas,
            null(),
            4,
            bufer.as_mut_ptr().cast::<u8>(),
            (bufer.len() * 8) as u32,
            &mut necesarios,
            &mut devueltos,
        )
    };
    if ok == 0 {
        return Err(format!("Windows no devolvió la lista de impresoras: {}", ultimo_error()));
    }

    let infos =
        unsafe { std::slice::from_raw_parts(bufer.as_ptr().cast::<PRINTER_INFO_4W>(), devueltos as usize) };
    let mut nombres: Vec<String> = infos
        .iter()
        .filter_map(|i| unsafe { desde_ancho(i.pPrinterName) })
        .collect();
    nombres.sort_by_key(|n| n.to_lowercase());
    nombres.dedup();
    Ok(nombres)
}

/// Impresora predeterminada del usuario con el que corre el POS, si tiene.
pub fn impresora_predeterminada() -> Option<String> {
    let mut largo = 0u32;
    unsafe {
        GetDefaultPrinterW(null_mut(), &mut largo);
        if largo == 0 || GetLastError() != ERROR_INSUFFICIENT_BUFFER {
            return None;
        }
        let mut bufer = vec![0u16; largo as usize];
        if GetDefaultPrinterW(bufer.as_mut_ptr(), &mut largo) == 0 {
            return None;
        }
        desde_ancho(bufer.as_ptr())
    }
}

/// Cierra la cola pase lo que pase, también si una llamada intermedia falla.
struct Cola(HANDLE);

impl Drop for Cola {
    fn drop(&mut self) {
        unsafe {
            ClosePrinter(self.0);
        }
    }
}

/// Manda `bytes` a la cola `impresora` como un trabajo RAW de una página.
pub fn enviar_raw(impresora: &str, documento: &str, bytes: &[u8]) -> Result<(), String> {
    let nombre = a_ancho(impresora);
    let mut manejador: HANDLE = null_mut();

    if unsafe { OpenPrinterW(nombre.as_ptr(), &mut manejador, null()) } == 0 {
        return Err(format!(
            "No se encontró la impresora «{impresora}» o no se pudo abrir: {}",
            ultimo_error()
        ));
    }
    let cola = Cola(manejador);

    let mut nombre_documento = a_ancho(documento);
    let mut tipo = a_ancho("RAW");
    let info = DOC_INFO_1W {
        pDocName: nombre_documento.as_mut_ptr(),
        pOutputFile: null_mut(),
        pDatatype: tipo.as_mut_ptr(),
    };

    unsafe {
        if StartDocPrinterW(cola.0, 1, &info) == 0 {
            return Err(format!("La impresora «{impresora}» rechazó el trabajo: {}", ultimo_error()));
        }
        if StartPagePrinter(cola.0) == 0 {
            let error = ultimo_error();
            EndDocPrinter(cola.0);
            return Err(format!("No se pudo iniciar la página en «{impresora}»: {error}"));
        }

        let mut escritos = 0u32;
        let ok = WritePrinter(cola.0, bytes.as_ptr().cast::<c_void>(), bytes.len() as u32, &mut escritos);
        let error = if ok == 0 { Some(ultimo_error()) } else { None };

        EndPagePrinter(cola.0);
        EndDocPrinter(cola.0);

        if let Some(error) = error {
            return Err(format!("No se pudo enviar el ticket a «{impresora}»: {error}"));
        }
        if escritos as usize != bytes.len() {
            return Err(format!(
                "La impresora «{impresora}» solo aceptó {escritos} de {} bytes del ticket.",
                bytes.len()
            ));
        }
    }

    Ok(())
}
