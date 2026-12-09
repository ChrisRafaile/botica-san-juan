fn main() {
    // Se declaran los comandos propios en el manifiesto de la aplicación para
    // que Tauri genere sus permisos `allow-*`. Sin esto cualquier comando
    // registrado quedaría expuesto a todas las ventanas sin pasar por las
    // capabilities; con esto, solo los que `capabilities/default.json`
    // concede explícitamente.
    tauri_build::try_build(tauri_build::Attributes::new().app_manifest(
        tauri_build::AppManifest::new().commands(&[
            "listar_impresoras",
            "imprimir_ticket_termico",
            "guardar_exportacion_contable",
            "estado_exportacion_contable",
            "abrir_carpeta_contable",
            "mostrar_en_explorador",
        ]),
    ))
    .expect("no se pudo preparar la compilación de Tauri");
}
