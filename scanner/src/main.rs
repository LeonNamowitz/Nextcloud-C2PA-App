// SPDX-FileCopyrightText: 2026 Leon Namowitz
// SPDX-License-Identifier: MIT

//! `c2pa-scan` — reads C2PA Content Credentials from a single local file and
//! prints one JSON object to stdout.
//!
//! Strictly offline: the binary is compiled without any HTTP stack, and remote
//! manifest / OCSP fetching is additionally disabled in the SDK settings. Assets
//! that only *reference* a remote manifest are reported as `"remote"`.
//!
//! Usage:
//!   c2pa-scan <path> [--format <mime-or-extension>] [--manifest <file.c2pa>]
//!   c2pa-scan --version
//!   c2pa-scan --formats
//!
//! Exit code is 0 whenever a JSON report was written (including "none",
//! "unreadable" and "invalid"); 2 on usage errors.

use std::{fs::File, io::BufReader, process::ExitCode};

use c2pa::{Context, Error, Reader, ValidationState};
use serde_json::{json, Value};

const SETTINGS: &str = r#"{
    "verify": {
        "remote_manifest_fetch": false,
        "ocsp_fetch": false,
        "ocsp_fetch_should_override": false
    }
}"#;

fn sdk() -> String {
    format!("{}/{}", c2pa::NAME, c2pa::VERSION)
}

fn report(state: &str, extra: Value) -> Value {
    let mut out = json!({
        "tool": env!("CARGO_PKG_NAME"),
        "version": env!("CARGO_PKG_VERSION"),
        "sdk": sdk(),
        "state": state,
    });
    if let (Value::Object(o), Value::Object(e)) = (&mut out, extra) {
        o.extend(e);
    }
    out
}

fn scan(path: &str, format: &str, manifest: Option<&str>) -> Value {
    let context = match Context::new().with_settings(SETTINGS) {
        Ok(c) => c,
        Err(e) => return report("error", json!({ "message": format!("settings: {e}") })),
    };

    let file = match File::open(path) {
        Ok(f) => f,
        Err(e) => return report("error", json!({ "message": format!("open: {e}") })),
    };

    let reader = Reader::from_context(context);
    let result = match manifest {
        // A detached manifest (e.g. a remote manifest the server downloaded on request),
        // validated against this asset. Still no network access from this binary.
        Some(m) => match std::fs::read(m) {
            Ok(data) => reader.with_manifest_data_and_stream(&data, format, BufReader::new(file)),
            Err(e) => return report("error", json!({ "message": format!("manifest: {e}") })),
        },
        // with_stream (not with_file) on purpose: no implicit sidecar lookups on disk.
        None => reader.with_stream(format, BufReader::new(file)),
    };

    match result {
        Ok(reader) => {
            let state = match reader.validation_state() {
                ValidationState::Trusted => "trusted",
                ValidationState::Valid => "valid",
                ValidationState::Invalid => "invalid",
                #[allow(unreachable_patterns)]
                _ => "well_formed",
            };
            let store: Value = serde_json::from_str(&reader.json()).unwrap_or(Value::Null);
            report(
                state,
                json!({ "embedded": reader.is_embedded(), "manifest_store": store }),
            )
        }
        Err(Error::JumbfNotFound) | Err(Error::ProvenanceMissing) => report("none", json!({})),
        Err(Error::RemoteManifestUrl(url)) | Err(Error::RemoteManifestFetch(url)) => {
            report("remote", json!({ "remote_url": url }))
        }
        Err(Error::UnsupportedType) => report("unsupported", json!({})),
        // The asset itself could not be read or parsed (empty, truncated, still being written,
        // or not actually in the declared format). Says nothing about Content Credentials, so
        // it must not be reported as "invalid".
        Err(
            e @ (Error::InvalidAsset(_)
            | Error::IoError(_)
            | Error::PdfReadError
            | Error::FileNotFound(_)
            | Error::NotFound
            | Error::InsufficientMemory),
        ) => report("unreadable", json!({ "message": e.to_string() })),
        // Everything else comes from parsing or validating a manifest that is present but broken.
        Err(e) => report("invalid", json!({ "message": e.to_string() })),
    }
}

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();

    match args.first().map(String::as_str) {
        Some("--version") => {
            println!("{}", json!({ "tool": env!("CARGO_PKG_NAME"), "version": env!("CARGO_PKG_VERSION"), "sdk": sdk() }));
            return ExitCode::SUCCESS;
        }
        Some("--formats") => {
            println!("{}", json!(Reader::supported_mime_types()));
            return ExitCode::SUCCESS;
        }
        Some(p) if !p.starts_with("--") => {
            let mut format = String::new();
            let mut manifest: Option<String> = None;
            let mut rest = args[1..].iter();
            while let Some(flag) = rest.next() {
                match (flag.as_str(), rest.next()) {
                    ("--format", Some(v)) => format = v.clone(),
                    ("--manifest", Some(v)) => manifest = Some(v.clone()),
                    _ => {
                        eprintln!("usage: c2pa-scan <path> [--format <mime>] [--manifest <file.c2pa>]");
                        return ExitCode::from(2);
                    }
                }
            }
            let format = if format.is_empty() {
                c2pa::format_from_path(p).unwrap_or_default()
            } else {
                format
            };
            println!("{}", scan(p, &format, manifest.as_deref()));
            ExitCode::SUCCESS
        }
        _ => {
            eprintln!("usage: c2pa-scan <path> [--format <mime>] [--manifest <file.c2pa>] | --version | --formats");
            ExitCode::from(2)
        }
    }
}
