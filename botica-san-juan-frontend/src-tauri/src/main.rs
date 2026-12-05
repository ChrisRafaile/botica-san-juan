// En release no se abre la consola negra detrás de la ventana del POS.
// En debug se deja para ver los mensajes al desarrollar.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

fn main() {
    boticas_pos_lib::run()
}
