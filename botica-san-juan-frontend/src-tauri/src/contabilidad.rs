//! Exportaciones para el contador guardadas en una carpeta ordenada.
//!
//! En el navegador cada Excel cae en Descargas con el nombre que sea; en la
//! caja se guardan en
//! `Documentos\Botica San Juan\Contabilidad\{AAAA}\{MM}-{Mes}\`, o en la
//! carpeta base que se elija en Configuración (por ejemplo, una de OneDrive).
//!
//! Comandos expuestos al frontend (ver `src/services/exportacionContable.ts`):
//!
//! - `guardar_exportacion_contable` → escribe el archivo. El contenido llega
//!   como cuerpo binario de la invocación (no como JSON: un ZIP de un mes se
//!   volvería un arreglo de millones de números) y los datos en cabeceras.
//! - `estado_exportacion_contable` → si el archivo del periodo ya existe y
//!   cuándo se guardó, para la generación automática del 1ro de cada mes.
//! - `abrir_carpeta_contable` → abre en el Explorador la carpeta del mes.
//! - `mostrar_en_explorador` → abre el Explorador con el archivo
//!   seleccionado.
//!
//! Solo se aceptan nombres `Registro_Ventas_*` y `Paquete_Contable_*` con
//! extensión xlsx, csv o zip y sin separadores de ruta: estos comandos no
//! sirven para escribir ni abrir cualquier archivo del equipo.

use std::fs;
use std::path::{Path, PathBuf};
use std::time::UNIX_EPOCH;

use serde::Serialize;
use tauri::ipc::{InvokeBody, Request};
use tauri::{AppHandle, Manager};

const MESES: [&str; 12] = [
    "Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre",
    "Noviembre", "Diciembre",
];

const PREFIJOS: [&str; 2] = ["Registro_Ventas_", "Paquete_Contable_"];
const EXTENSIONES: [&str; 3] = ["xlsx", "csv", "zip"];

#[derive(Debug, Clone, Serialize)]
pub struct ArchivoGuardado {
    pub ruta: String,
    pub carpeta: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct EstadoExportacion {
    pub ruta: String,
    pub existe: bool,
    /// Milisegundos desde 1970 de la última escritura, si existe.
    pub modificado_ms: Option<u64>,
}

/// `{base}\{AAAA}\{MM}-{Mes}`, por ejemplo `...\2026\11-Noviembre`.
pub fn carpeta_periodo(base: &Path, anio: u16, mes: u8) -> Result<PathBuf, String> {
    if !(2000..=2100).contains(&anio) {
        return Err(format!("Año fuera de rango: {anio}."));
    }
    if !(1..=12).contains(&mes) {
        return Err(format!("Mes fuera de rango: {mes}."));
    }
    Ok(base.join(anio.to_string()).join(format!("{mes:02}-{}", MESES[usize::from(mes) - 1])))
}

pub fn validar_nombre(nombre: &str) -> Result<(), String> {
    let invalido = || format!("Nombre de archivo no permitido: {nombre}");
    if nombre.is_empty()
        || nombre.len() > 120
        || nombre.contains("..")
        || nombre.chars().any(|c| matches!(c, '/' | '\\' | ':' | '*' | '?' | '"' | '<' | '>' | '|') || c.is_control())
    {
        return Err(invalido());
    }
    if !PREFIJOS.iter().any(|p| nombre.starts_with(p)) {
        return Err(invalido());
    }
    let extension = Path::new(nombre).extension().and_then(|e| e.to_str()).unwrap_or("");
    if !EXTENSIONES.contains(&extension.to_ascii_lowercase().as_str()) {
        return Err(invalido());
    }
    Ok(())
}

/// Decodifica `%XX` (las cabeceras HTTP solo llevan ASCII y la carpeta base
/// puede tener tildes, como `Escritorio\Contabilidad Año`).
pub fn decodificar_porcentaje(texto: &str) -> Result<String, String> {
    let bytes = texto.as_bytes();
    let mut salida = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        if bytes[i] == b'%' {
            let par = texto.get(i + 1..i + 3).ok_or("Cabecera mal codificada.")?;
            salida.push(u8::from_str_radix(par, 16).map_err(|_| "Cabecera mal codificada.")?);
            i += 3;
        } else {
            salida.push(bytes[i]);
            i += 1;
        }
    }
    String::from_utf8(salida).map_err(|_| "Cabecera mal codificada.".to_string())
}

/// La carpeta base elegida en Configuración, o la predeterminada en
/// Documentos. Una carpeta elegida tiene que ser una ruta absoluta.
fn resolver_base(app: &AppHandle, carpeta_base: Option<&str>) -> Result<PathBuf, String> {
    match carpeta_base.map(str::trim).filter(|c| !c.is_empty()) {
        Some(carpeta) => {
            let ruta = PathBuf::from(carpeta);
            if !ruta.is_absolute() {
                return Err(format!("La carpeta contable debe ser una ruta completa, como C:\\Users\\...: {carpeta}"));
            }
            Ok(ruta)
        }
        None => {
            let documentos = app
                .path()
                .document_dir()
                .map_err(|e| format!("No se encontró la carpeta Documentos: {e}"))?;
            Ok(documentos.join("Botica San Juan").join("Contabilidad"))
        }
    }
}

fn cabecera(request: &Request<'_>, nombre: &str) -> Result<Option<String>, String> {
    match request.headers().get(nombre) {
        None => Ok(None),
        Some(valor) => {
            let texto = valor.to_str().map_err(|_| format!("Cabecera {nombre} no válida."))?;
            decodificar_porcentaje(texto).map(Some)
        }
    }
}

fn cabecera_obligatoria(request: &Request<'_>, nombre: &str) -> Result<String, String> {
    cabecera(request, nombre)?.ok_or_else(|| format!("Falta la cabecera {nombre}."))
}

fn modificado_ms(ruta: &Path) -> Option<u64> {
    let fecha = fs::metadata(ruta).ok()?.modified().ok()?;
    Some(fecha.duration_since(UNIX_EPOCH).ok()?.as_millis() as u64)
}

#[tauri::command]
pub fn guardar_exportacion_contable(app: AppHandle, request: Request<'_>) -> Result<ArchivoGuardado, String> {
    let InvokeBody::Raw(contenido) = request.body() else {
        return Err("El archivo debe enviarse como contenido binario.".into());
    };
    if contenido.is_empty() {
        return Err("El archivo descargado está vacío.".into());
    }
    let nombre = cabecera_obligatoria(&request, "x-nombre")?;
    validar_nombre(&nombre)?;
    let anio: u16 = cabecera_obligatoria(&request, "x-anio")?.parse().map_err(|_| "Año no válido.")?;
    let mes: u8 = cabecera_obligatoria(&request, "x-mes")?.parse().map_err(|_| "Mes no válido.")?;
    let base = resolver_base(&app, cabecera(&request, "x-carpeta-base")?.as_deref())?;

    let carpeta = carpeta_periodo(&base, anio, mes)?;
    fs::create_dir_all(&carpeta)
        .map_err(|e| format!("No se pudo crear la carpeta {}: {e}", carpeta.display()))?;

    // Se escribe en un temporal y se renombra: si se corta a la mitad no
    // queda un Excel truncado con el nombre bueno (que la generación
    // automática daría por hecho).
    let destino = carpeta.join(&nombre);
    let temporal = carpeta.join(format!("{nombre}.parcial"));
    fs::write(&temporal, contenido).map_err(|e| format!("No se pudo guardar {}: {e}", destino.display()))?;
    if destino.exists() {
        // Windows no reemplaza al renombrar; si el Excel está abierto, falla
        // aquí con un mensaje claro en vez de dejar el temporal.
        if let Err(e) = fs::remove_file(&destino) {
            let _ = fs::remove_file(&temporal);
            return Err(format!("No se pudo reemplazar {} (¿está abierto en Excel?): {e}", destino.display()));
        }
    }
    fs::rename(&temporal, &destino).map_err(|e| format!("No se pudo guardar {}: {e}", destino.display()))?;

    Ok(ArchivoGuardado {
        ruta: destino.display().to_string(),
        carpeta: carpeta.display().to_string(),
    })
}

#[tauri::command]
pub fn estado_exportacion_contable(
    app: AppHandle,
    carpeta_base: Option<String>,
    anio: u16,
    mes: u8,
    nombre: String,
) -> Result<EstadoExportacion, String> {
    validar_nombre(&nombre)?;
    let base = resolver_base(&app, carpeta_base.as_deref())?;
    let ruta = carpeta_periodo(&base, anio, mes)?.join(&nombre);
    let existe = ruta.is_file();
    Ok(EstadoExportacion {
        modificado_ms: if existe { modificado_ms(&ruta) } else { None },
        ruta: ruta.display().to_string(),
        existe,
    })
}

#[tauri::command]
pub fn abrir_carpeta_contable(
    app: AppHandle,
    carpeta_base: Option<String>,
    anio: Option<u16>,
    mes: Option<u8>,
) -> Result<String, String> {
    let base = resolver_base(&app, carpeta_base.as_deref())?;
    let carpeta = match (anio, mes) {
        (Some(anio), Some(mes)) => carpeta_periodo(&base, anio, mes)?,
        _ => base,
    };
    fs::create_dir_all(&carpeta)
        .map_err(|e| format!("No se pudo crear la carpeta {}: {e}", carpeta.display()))?;
    explorador::abrir_carpeta(&carpeta)?;
    Ok(carpeta.display().to_string())
}

#[tauri::command]
pub fn mostrar_en_explorador(ruta: String) -> Result<(), String> {
    let ruta = PathBuf::from(ruta);
    let nombre = ruta.file_name().and_then(|n| n.to_str()).unwrap_or("");
    validar_nombre(nombre)?;
    if !ruta.is_absolute() || !ruta.is_file() {
        return Err(format!("No se encontró el archivo {}.", ruta.display()));
    }
    explorador::seleccionar(&ruta)
}

#[cfg(windows)]
mod explorador {
    use std::os::windows::process::CommandExt;
    use std::path::Path;
    use std::process::Command;

    // explorer.exe devuelve código 1 aunque abra bien: no se mira el estado,
    // solo que haya arrancado.
    pub fn abrir_carpeta(carpeta: &Path) -> Result<(), String> {
        if !carpeta.is_dir() {
            return Err(format!("No existe la carpeta {}.", carpeta.display()));
        }
        Command::new("explorer.exe")
            .arg(carpeta)
            .spawn()
            .map(|_| ())
            .map_err(|e| format!("No se pudo abrir el Explorador: {e}"))
    }

    /// `/select,"ruta"` marca el archivo sin abrirlo. Va como argumento
    /// crudo porque explorer no entiende las comillas que pone Rust
    /// alrededor de todo el argumento cuando la ruta tiene espacios. Una
    /// ruta de Windows no puede contener comillas.
    pub fn seleccionar(archivo: &Path) -> Result<(), String> {
        Command::new("explorer.exe")
            .raw_arg(format!("/select,\"{}\"", archivo.display()))
            .spawn()
            .map(|_| ())
            .map_err(|e| format!("No se pudo abrir el Explorador: {e}"))
    }
}

#[cfg(not(windows))]
mod explorador {
    use std::path::Path;

    pub fn abrir_carpeta(_: &Path) -> Result<(), String> {
        Err("Abrir el Explorador solo está disponible en Windows.".into())
    }

    pub fn seleccionar(_: &Path) -> Result<(), String> {
        Err("Abrir el Explorador solo está disponible en Windows.".into())
    }
}

#[cfg(test)]
mod pruebas {
    use super::*;

    #[test]
    fn la_carpeta_del_mes_lleva_anio_y_mes_con_nombre() {
        let base = Path::new("C:/Contabilidad");
        assert_eq!(carpeta_periodo(base, 2026, 11).unwrap(), base.join("2026").join("11-Noviembre"));
        assert_eq!(carpeta_periodo(base, 2027, 1).unwrap(), base.join("2027").join("01-Enero"));
        assert!(carpeta_periodo(base, 2026, 13).is_err());
        assert!(carpeta_periodo(base, 2026, 0).is_err());
        assert!(carpeta_periodo(base, 1999, 5).is_err());
    }

    #[test]
    fn solo_acepta_los_nombres_de_las_exportaciones_contables() {
        for bueno in [
            "Registro_Ventas_2026-11.xlsx",
            "Registro_Ventas_Interno_2026-11.xlsx",
            "Registro_Ventas_2026-11.csv",
            "Paquete_Contable_2026-11.zip",
            "Registro_Ventas_2026-11-01_al_2026-11-15.xlsx",
        ] {
            assert!(validar_nombre(bueno).is_ok(), "{bueno}");
        }
        for malo in [
            "",
            "otro.xlsx",
            "Registro_Ventas_2026-11.exe",
            "Registro_Ventas_..\\..\\x.xlsx",
            "Registro_Ventas_a/b.xlsx",
            "Registro_Ventas_C:x.xlsx",
            "Registro_Ventas_2026-11",
        ] {
            assert!(validar_nombre(malo).is_err(), "{malo}");
        }
    }

    #[test]
    fn decodifica_tildes_de_la_carpeta_base() {
        assert_eq!(
            decodificar_porcentaje("C%3A%5CUsers%5CJos%C3%A9%5COneDrive").unwrap(),
            "C:\\Users\\José\\OneDrive"
        );
        assert_eq!(decodificar_porcentaje("2026").unwrap(), "2026");
        assert!(decodificar_porcentaje("%G1").is_err());
        assert!(decodificar_porcentaje("abc%2").is_err());
    }
}
