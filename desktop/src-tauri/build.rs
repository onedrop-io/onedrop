fn main() {
    sidecar_placeholder();
    tauri_build::build()
}

/// The bundled `onedrop` command (WT-010) is built by `cli/dist/sidecar.mjs` before `tauri dev` and `tauri build`.
/// A plain `cargo build` or `cargo test` of the app doesn't run it, and Tauri refuses to build without the file, so a
/// debug build gets an empty stand-in (never a release: there the real one must be there).
fn sidecar_placeholder() {
    let target = std::env::var("TARGET").unwrap_or_default();
    let exe = if target.contains("windows") { ".exe" } else { "" };
    let path = std::path::Path::new("binaries").join(format!("onedrop-cli-{target}{exe}"));

    if std::env::var("PROFILE").as_deref() == Ok("debug") && !path.exists() {
        let _ = std::fs::create_dir_all("binaries");
        let _ = std::fs::write(&path, b"");
    }
}
