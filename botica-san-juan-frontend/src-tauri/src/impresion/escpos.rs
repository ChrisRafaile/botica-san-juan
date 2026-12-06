//! Armado de tickets en ESC/POS.
//!
//! Es una función pura —ticket de entrada, bytes de salida— a propósito: así
//! se prueba con `cargo test` en cualquier sistema, sin impresora ni spooler,
//! y el código que habla con Windows queda reducido a "mandar estos bytes".

use serde::Deserialize;

// ------------------------------------------------------------------ contrato

/// Ancho físico del rollo. Decide el tamaño del módulo del QR.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
pub enum Ancho {
    #[serde(rename = "80mm")]
    Mm80,
    #[serde(rename = "58mm")]
    Mm58,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Alineacion {
    #[default]
    Izquierda,
    Centro,
    Derecha,
}

/// Una línea del ticket, ya cortada al ancho por el frontend.
#[derive(Debug, Clone, Deserialize)]
pub struct LineaTicket {
    pub texto: String,
    #[serde(default)]
    pub alineacion: Alineacion,
    #[serde(default)]
    pub negrita: bool,
    #[serde(default)]
    pub doble: bool,
}

/// Contrato fijo con `src/services/impresionNativa.ts`. Los campos son de una
/// sola palabra, así que el camelCase de TypeScript coincide sin renombrar.
#[derive(Debug, Clone, Deserialize)]
pub struct TicketTermico {
    pub ancho: Ancho,
    pub columnas: u32,
    pub lineas: Vec<LineaTicket>,
    #[serde(default)]
    pub qr: Option<String>,
    #[serde(default)]
    pub pie: Vec<LineaTicket>,
    #[serde(default = "por_defecto_cortar")]
    pub cortar: bool,
}

fn por_defecto_cortar() -> bool {
    true
}

// ----------------------------------------------------------------- comandos

const ESC: u8 = 0x1B;
const GS: u8 = 0x1D;
const LF: u8 = 0x0A;

/// `ESC @`: deja la impresora en su estado de fábrica. Sin esto, una
/// negrita que quedó activa en el ticket anterior contamina el siguiente.
pub const INICIALIZAR: [u8; 2] = [ESC, b'@'];

/// `ESC t 2`: página de códigos 850. Es la que traen prácticamente todas las
/// ticketeras genéricas (la POS-80C de la botica incluida) y tiene á, é, í,
/// ó, ú, ñ, Ñ, ü, ¿, ¡ y °, que es todo lo que un ticket en castellano usa.
pub const PAGINA_CP850: [u8; 3] = [ESC, b't', 2];

/// `GS V 66 0`: avance hasta la cuchilla y corte parcial.
pub const CORTE: [u8; 4] = [GS, b'V', 66, 0];

/// Límite práctico del almacén de símbolo QR de las ticketeras. La cadena
/// SUNAT ronda los 100 bytes; algo cerca de este tope es un error de datos.
const QR_MAX_BYTES: usize = 7_000;

fn alinear(n: Alineacion) -> [u8; 3] {
    let v = match n {
        Alineacion::Izquierda => 0,
        Alineacion::Centro => 1,
        Alineacion::Derecha => 2,
    };
    [ESC, b'a', v]
}

fn negrita(activa: bool) -> [u8; 3] {
    [ESC, b'E', u8::from(activa)]
}

/// `GS ! n`: 0x11 es doble alto y doble ancho; 0x00 vuelve al tamaño normal.
fn tamano(doble: bool) -> [u8; 3] {
    [GS, b'!', if doble { 0x11 } else { 0x00 }]
}

/// Escribe una línea con su formato y la cierra devolviendo el formato a lo
/// normal. Cada línea fija su propio estado: no se confía en lo que dejó la
/// anterior, porque si una línea falla a medias el resto saldría deformado.
fn escribir_linea(salida: &mut Vec<u8>, linea: &LineaTicket) {
    salida.extend_from_slice(&alinear(linea.alineacion));
    salida.extend_from_slice(&negrita(linea.negrita));
    salida.extend_from_slice(&tamano(linea.doble));
    salida.extend(codificar_cp850(&linea.texto));
    salida.push(LF);
    salida.extend_from_slice(&negrita(false));
    salida.extend_from_slice(&tamano(false));
}

/// Bloque `GS ( k` completo para un QR modelo 2, corrección M, centrado.
///
/// El QR lo dibuja la propia impresora: es nítido a 203 dpi y no hay que
/// rasterizar una imagen ni mandar kilobytes de bits por el USB.
pub fn bloque_qr(datos: &str, ancho: Ancho) -> Result<Vec<u8>, String> {
    let bytes = datos.as_bytes();
    if bytes.is_empty() {
        return Err("El código QR está vacío.".into());
    }
    if bytes.len() > QR_MAX_BYTES {
        return Err(format!(
            "El código QR es demasiado largo ({} bytes); el máximo es {QR_MAX_BYTES}.",
            bytes.len()
        ));
    }

    // Módulo de 6 puntos en 80 mm y 5 en 58 mm: un QR SUNAT queda de unos
    // 3 cm, que los lectores de celular leen sin acercarse demasiado.
    let modulo: u8 = match ancho {
        Ancho::Mm80 => 6,
        Ancho::Mm58 => 5,
    };

    let mut b = Vec::with_capacity(bytes.len() + 32);
    b.extend_from_slice(&alinear(Alineacion::Centro));
    // Función 165: modelo 2.
    b.extend_from_slice(&[GS, b'(', b'k', 4, 0, 49, 65, 50, 0]);
    // Función 167: tamaño del módulo.
    b.extend_from_slice(&[GS, b'(', b'k', 3, 0, 49, 67, modulo]);
    // Función 169: nivel de corrección M (48 = L, 49 = M, 50 = Q, 51 = H).
    b.extend_from_slice(&[GS, b'(', b'k', 3, 0, 49, 69, 49]);
    // Función 180: guardar los datos. La longitud cuenta los 3 bytes de
    // cabecera (cn, fn, m) además de los datos.
    let largo = bytes.len() + 3;
    b.extend_from_slice(&[GS, b'(', b'k', (largo & 0xFF) as u8, (largo >> 8) as u8, 49, 80, 48]);
    b.extend_from_slice(bytes);
    // Función 181: imprimir lo guardado.
    b.extend_from_slice(&[GS, b'(', b'k', 3, 0, 49, 81, 48]);
    b.push(LF);
    b.extend_from_slice(&alinear(Alineacion::Izquierda));
    Ok(b)
}

/// Convierte el ticket completo en los bytes que se mandan en modo RAW.
pub fn construir_ticket(ticket: &TicketTermico) -> Result<Vec<u8>, String> {
    if ticket.columnas == 0 {
        return Err("El ticket no indica cuántas columnas tiene el rollo.".into());
    }

    let mut salida = Vec::with_capacity(64 * (ticket.lineas.len() + ticket.pie.len() + 8));
    salida.extend_from_slice(&INICIALIZAR);
    salida.extend_from_slice(&PAGINA_CP850);

    for linea in &ticket.lineas {
        escribir_linea(&mut salida, linea);
    }

    if let Some(qr) = ticket.qr.as_deref().map(str::trim).filter(|q| !q.is_empty()) {
        salida.extend(bloque_qr(qr, ticket.ancho)?);
    }

    for linea in &ticket.pie {
        escribir_linea(&mut salida, linea);
    }

    salida.extend_from_slice(&alinear(Alineacion::Izquierda));
    // Unas líneas en blanco para que el texto supere la cuchilla: entre el
    // cabezal y la cuchilla de una ticketera de 80 mm hay ~4 líneas.
    salida.extend_from_slice(&[ESC, b'd', 4]);
    if ticket.cortar {
        salida.extend_from_slice(&CORTE);
    }

    Ok(salida)
}

// --------------------------------------------------------------- CP850

/// Codifica texto a la página 850 con una tabla propia.
///
/// Se hace a mano y no con una crate de codificaciones porque solo hacen
/// falta unas decenas de caracteres y así queda claro qué sale en papel. Lo
/// que CP850 no tiene se translitera (comillas tipográficas, guiones largos,
/// el euro) y, si no hay equivalente, sale `?`: un carácter raro en un ticket
/// es preferible a un byte que la impresora interprete como comando.
pub fn codificar_cp850(texto: &str) -> Vec<u8> {
    let mut salida = Vec::with_capacity(texto.len());
    for c in texto.chars() {
        match c {
            // Los caracteres de control se neutralizan. El texto viene de la
            // base (nombres de producto, razón social del cliente): un ESC o
            // un GS colado ahí cambiaría el formato o cortaría el papel.
            '\t' => salida.push(b' '),
            c if (c as u32) < 0x20 || c as u32 == 0x7F => salida.push(b' '),
            c if c.is_ascii() => salida.push(c as u8),
            c => match a_cp850(c) {
                Some(b) => salida.push(b),
                None => salida.extend_from_slice(transliterar(c).as_bytes()),
            },
        }
    }
    salida
}

fn a_cp850(c: char) -> Option<u8> {
    Some(match c {
        'Ç' => 0x80,
        'ü' => 0x81,
        'é' => 0x82,
        'â' => 0x83,
        'ä' => 0x84,
        'à' => 0x85,
        'å' => 0x86,
        'ç' => 0x87,
        'ê' => 0x88,
        'ë' => 0x89,
        'è' => 0x8A,
        'ï' => 0x8B,
        'î' => 0x8C,
        'ì' => 0x8D,
        'Ä' => 0x8E,
        'Å' => 0x8F,
        'É' => 0x90,
        'ô' => 0x93,
        'ö' => 0x94,
        'ò' => 0x95,
        'û' => 0x96,
        'ù' => 0x97,
        'Ö' => 0x99,
        'Ü' => 0x9A,
        '£' => 0x9C,
        '×' => 0x9E,
        'á' => 0xA0,
        'í' => 0xA1,
        'ó' => 0xA2,
        'ú' => 0xA3,
        'ñ' => 0xA4,
        'Ñ' => 0xA5,
        'ª' => 0xA6,
        'º' => 0xA7,
        '¿' => 0xA8,
        '®' => 0xA9,
        '½' => 0xAB,
        '¼' => 0xAC,
        '¡' => 0xAD,
        '«' => 0xAE,
        '»' => 0xAF,
        'Á' => 0xB5,
        'Â' => 0xB6,
        'À' => 0xB7,
        '©' => 0xB8,
        '¢' => 0xBD,
        '¥' => 0xBE,
        'È' => 0xD4,
        'Ê' => 0xD2,
        'Í' => 0xD6,
        'Î' => 0xD7,
        'Ì' => 0xDE,
        'Ó' => 0xE0,
        'Ô' => 0xE2,
        'Ò' => 0xE3,
        'µ' => 0xE6,
        'Ú' => 0xE9,
        'Û' => 0xEA,
        'Ù' => 0xEB,
        '´' => 0xEF,
        '±' => 0xF1,
        '§' => 0xF5,
        '÷' => 0xF6,
        '°' => 0xF8,
        '·' => 0xFA,
        '¹' => 0xFB,
        '³' => 0xFC,
        '²' => 0xFD,
        '\u{00A0}' => 0xFF,
        _ => return None,
    })
}

fn transliterar(c: char) -> &'static str {
    match c {
        '‘' | '’' | '‚' | '′' => "'",
        '“' | '”' | '„' | '″' => "\"",
        '–' | '—' | '−' | '‐' => "-",
        '…' => "...",
        '€' => "EUR",
        '•' => "*",
        '™' => "TM",
        'ý' | 'ÿ' => "y",
        'Ý' => "Y",
        'ã' | 'ā' => "a",
        'õ' | 'ø' => "o",
        'Ã' => "A",
        'Õ' | 'Ø' => "O",
        'ś' | 'š' => "s",
        'Š' => "S",
        'ž' | 'ź' | 'ż' => "z",
        'Ž' => "Z",
        _ => "?",
    }
}

// ------------------------------------------------------------------ pruebas

#[cfg(test)]
mod pruebas {
    use super::*;

    fn linea(texto: &str) -> LineaTicket {
        LineaTicket {
            texto: texto.into(),
            alineacion: Alineacion::Izquierda,
            negrita: false,
            doble: false,
        }
    }

    fn ticket_base() -> TicketTermico {
        TicketTermico {
            ancho: Ancho::Mm80,
            columnas: 48,
            lineas: vec![linea("BOTICA SAN JUAN")],
            qr: None,
            pie: vec![],
            cortar: true,
        }
    }

    fn contiene(pajar: &[u8], aguja: &[u8]) -> bool {
        pajar.windows(aguja.len()).any(|w| w == aguja)
    }

    #[test]
    fn empieza_inicializando_y_fijando_cp850() {
        let bytes = construir_ticket(&ticket_base()).unwrap();
        assert_eq!(&bytes[..2], &[0x1B, 0x40]);
        assert_eq!(&bytes[2..5], &[0x1B, 0x74, 0x02]);
    }

    #[test]
    fn codifica_la_enie_y_las_tildes_en_cp850() {
        assert_eq!(codificar_cp850("Ñ"), vec![0xA5]);
        assert_eq!(codificar_cp850("ñ"), vec![0xA4]);
        assert_eq!(
            codificar_cp850("áéíóú ÁÉÍÓÚ ü °"),
            vec![0xA0, 0x82, 0xA1, 0xA2, 0xA3, b' ', 0xB5, 0x90, 0xD6, 0xE0, 0xE9, b' ', 0x81, b' ', 0xF8]
        );

        let mut t = ticket_base();
        t.lineas = vec![linea("PEÑA")];
        let bytes = construir_ticket(&t).unwrap();
        assert!(contiene(&bytes, &[b'P', b'E', 0xA5, b'A', 0x0A]));
    }

    #[test]
    fn translitera_lo_que_cp850_no_tiene_y_neutraliza_comandos() {
        assert_eq!(codificar_cp850("“Hola” — 5€"), b"\"Hola\" - 5EUR".to_vec());
        assert_eq!(codificar_cp850("中"), b"?".to_vec());
        // Un ESC dentro de un nombre de producto no debe llegar a la impresora.
        assert_eq!(codificar_cp850("A\u{1B}d\u{1D}VB"), b"A d VB".to_vec());
    }

    #[test]
    fn aplica_alineacion_negrita_y_doble_por_linea() {
        let mut t = ticket_base();
        t.lineas = vec![LineaTicket {
            texto: "TOTAL".into(),
            alineacion: Alineacion::Derecha,
            negrita: true,
            doble: true,
        }];
        let bytes = construir_ticket(&t).unwrap();
        assert!(contiene(
            &bytes,
            &[0x1B, b'a', 2, 0x1B, b'E', 1, 0x1D, b'!', 0x11, b'T', b'O', b'T', b'A', b'L', 0x0A, 0x1B, b'E', 0, 0x1D, b'!', 0]
        ));
    }

    #[test]
    fn arma_el_bloque_qr_modelo_2_correccion_m() {
        let datos = "20123456789|03|B001|123|1.80|11.80|2026-12-05|1|12345678|";
        let mut t = ticket_base();
        t.qr = Some(datos.into());
        t.pie = vec![linea("Gracias")];
        let bytes = construir_ticket(&t).unwrap();

        // Modelo 2, módulo 6 (80 mm) y corrección M.
        assert!(contiene(&bytes, &[0x1D, 0x28, 0x6B, 4, 0, 49, 65, 50, 0]));
        assert!(contiene(&bytes, &[0x1D, 0x28, 0x6B, 3, 0, 49, 67, 6]));
        assert!(contiene(&bytes, &[0x1D, 0x28, 0x6B, 3, 0, 49, 69, 49]));

        // Guardado con la longitud correcta (datos + 3) seguido de los datos.
        let largo = datos.len() + 3;
        let mut guardar = vec![0x1D, 0x28, 0x6B, (largo & 0xFF) as u8, (largo >> 8) as u8, 49, 80, 48];
        guardar.extend_from_slice(datos.as_bytes());
        assert!(contiene(&bytes, &guardar));

        // Impresión del símbolo, y el pie va después del QR.
        let imprimir = [0x1D, 0x28, 0x6B, 3, 0, 49, 81, 48];
        let pos_qr = bytes.windows(imprimir.len()).position(|w| w == imprimir).unwrap();
        let pos_pie = bytes.windows(7).position(|w| w == b"Gracias").unwrap();
        assert!(pos_pie > pos_qr);
    }

    #[test]
    fn el_qr_de_58mm_usa_modulo_5_y_va_centrado() {
        let b = bloque_qr("ABC", Ancho::Mm58).unwrap();
        assert_eq!(&b[..3], &[0x1B, b'a', 1]);
        assert!(contiene(&b, &[0x1D, 0x28, 0x6B, 3, 0, 49, 67, 5]));
    }

    #[test]
    fn rechaza_qr_vacio_o_desmesurado() {
        assert!(bloque_qr("", Ancho::Mm80).is_err());
        assert!(bloque_qr(&"x".repeat(QR_MAX_BYTES + 1), Ancho::Mm80).is_err());

        // Un QR en blanco en el ticket se omite en lugar de fallar.
        let mut t = ticket_base();
        t.qr = Some("   ".into());
        let bytes = construir_ticket(&t).unwrap();
        assert!(!contiene(&bytes, &[0x1D, 0x28, 0x6B]));
    }

    #[test]
    fn corta_al_final_solo_si_se_pide() {
        let bytes = construir_ticket(&ticket_base()).unwrap();
        assert!(bytes.ends_with(&[0x1B, b'd', 4, 0x1D, b'V', 66, 0]));

        let mut t = ticket_base();
        t.cortar = false;
        let bytes = construir_ticket(&t).unwrap();
        assert!(!contiene(&bytes, &CORTE));
        assert!(bytes.ends_with(&[0x1B, b'd', 4]));
    }

    #[test]
    fn deserializa_el_contrato_de_typescript_con_valores_por_omision() {
        let json = r#"{
            "ancho": "58mm",
            "columnas": 32,
            "lineas": [
                { "texto": "BOTICA", "alineacion": "centro", "negrita": true },
                { "texto": "Item" }
            ],
            "qr": null
        }"#;
        let t: TicketTermico = serde_json::from_str(json).unwrap();
        assert_eq!(t.ancho, Ancho::Mm58);
        assert_eq!(t.lineas[0].alineacion, Alineacion::Centro);
        assert!(t.lineas[0].negrita);
        assert!(!t.lineas[1].doble);
        assert!(t.qr.is_none());
        assert!(t.pie.is_empty());
        assert!(t.cortar, "cortar debe valer true si no se envía");
    }

    #[test]
    fn rechaza_columnas_cero() {
        let mut t = ticket_base();
        t.columnas = 0;
        assert!(construir_ticket(&t).is_err());
    }
}
