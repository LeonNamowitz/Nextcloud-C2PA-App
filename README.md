# Nextcloud-C2PA-App

**Content Credentials** for Nextcloud (33–35), by Leon Namowitz. The app checks files for embedded [C2PA](https://c2pa.org) Content Credentials and shows the result in the Files app:

- **Badge** in the file row: `CR` for valid, `CR invalid`, or `CR remote`, plus an `AI` chip when the manifest declares generative-AI content. Clicking the badge opens the sidebar.
- **Credentials sidebar tab**: status, signer and signing time, app or device used, actions (edit history), ingredients, validation messages, manifest history and the raw manifest JSON. It also has **Scan again** and, for files whose manifest is stored remotely, **Fetch remote manifest**.

Supported: PDF, JPEG, PNG, WebP, GIF, TIFF, HEIC/HEIF, AVIF, JPEG XL, DNG, SVG, MP4/MOV/M4V/AVI, MP3/M4A/WAV/FLAC, EPUB, DOCX/XLSX/PPTX and OpenDocument.

## How it works

```
upload / write ──► Nextcloud file-metadata pipeline ──► MetadataListener
                                                         │  ≤ live_max_size: scan now
                                                         │  larger: background job (cron)
first install ──► InitialScanJob (cron, resumable) ──────┤
                                                         ▼
                                bin/c2pa-scan-<arch>  (Rust, c2pa-rs 0.92, static binary, no network code)
                                                         ▼
                 file metadata  c2pa-state / c2pa-summary ──► PROPFIND nc:metadata-c2pa-* ──► badge
                 sidebar tab ──► OCS /apps/contentcredentials/api/v1/files/{id} ──► full manifest (cached)
```

- **Offline by default.** `c2pa-scan` is compiled without any HTTP client, and remote-manifest and OCSP fetching are switched off. Files that only point to a remote manifest show **CR remote**.
- **Remote manifests only on request.** The **Fetch remote manifest** button makes the Nextcloud server download the manifest through Nextcloud's HTTP client. That client blocks local and private addresses and honours your proxy. The download is limited to 20 MiB and 3 redirects. The manifest is checked against the file and stored in app data, so later rescans of the same content reuse it. Admins can turn this off.
- **Existing files are scanned automatically after the first install.** A resumable cron job works through every user's files a few minutes at a time. It skips shares, which are scanned through their owner, and external storage.
- **No trust list.** A correct signature is reported as *valid*, meaning cryptographically intact and showing who signed. It does not mean *trusted*.
- **Can't be forged by users.** The metadata keys are registered with `EDIT_FORBIDDEN`, so users can't PROPPATCH a fake "valid" state onto a file.
- Results are tied to the file's etag. Editing a file triggers a new scan.

## Build

Everything builds in Docker, so you don't need Rust or Node locally:

```sh
./build.sh                          # x86_64 scanner + frontend + installer + app archive in build/
ARCHES="x86_64 aarch64" ./build.sh  # also ARM64 (slow, QEMU emulation)
```

Releasing a new version:

```sh
sh bump-version.sh 0.3.2            # sets the version in info.xml, package*.json, Cargo.*, README (or: make version v0.3.2)
git commit -am "v0.3.2" && git push
git tag v0.3.2 && git push origin v0.3.2   # GitHub Actions builds and publishes the release (or: make release)
```

## Install (Nextcloud in Docker, including AIO)

The installer is a single self-contained shell script with the app embedded. Download the latest release on the Docker host that runs Nextcloud and run it there:

```sh
curl -fLO https://github.com/LeonNamowitz/Nextcloud-C2PA-App/releases/latest/download/contentcredentials-install.sh
sudo sh contentcredentials-install.sh            # same options as below (--scan, --container NAME, --uninstall)
```

Or build it yourself: `./build.sh` produces `build/contentcredentials-<version>-install.sh`. Copy it to the Docker host and run it there:

```sh
scp build/contentcredentials-0.3.1-install.sh you@server:
ssh you@server
sudo sh contentcredentials-0.3.1-install.sh                            # auto-detects nextcloud-aio-nextcloud
sudo sh contentcredentials-0.3.1-install.sh --scan                     # ...and scan all existing files right now
sudo sh contentcredentials-0.3.1-install.sh --container my-nextcloud   # non-AIO container name
sudo sh contentcredentials-0.3.1-install.sh --uninstall
```

The installer copies the app into the container's `custom_apps` and checks that the scanner binary runs there. It then enables the app. Running a newer installer upgrades in place. PHP picks up the new code within about a minute, once the OPcache revalidates. `custom_apps` sits on the persistent volume, so the app survives AIO container updates. Afterwards the app shows up under **Apps → Your apps**, where you can enable or disable it. **Administration settings → Overview** shows a "Content Credentials scanner" check.

Manual install: unpack `build/contentcredentials-<version>.tar.gz` into the container's `/var/www/html/custom_apps`, `chown -R www-data:www-data` it, then `occ app:enable contentcredentials`.

## Configuration (optional)

| Key | Default | Meaning |
|---|---|---|
| `remote_fetch` | `yes` | `no` hides and blocks the "Fetch remote manifest" button |
| `remote_fetch_max_size` | `20971520` (20 MiB) | Maximum size of a downloaded remote manifest |
| `live_max_size` | `26214400` (25 MiB) | Files up to this size are scanned during upload. Larger ones are scanned by the next cron run |
| `max_file_size` | `1073741824` (1 GiB) | Larger files are not scanned (`too_large`) |
| `timeout` | `120` | Seconds per scan |
| `scanner_path` | bundled binary | Use a different `c2pa-scan` binary |
| `initial_scan_done` | set by the app | Set to `false` (type boolean) to re-run the scan of all existing files. Upgrades that change how results are computed do this automatically |

```sh
docker exec --user www-data nextcloud-aio-nextcloud php occ config:app:set contentcredentials remote_fetch --value no
docker exec --user www-data nextcloud-aio-nextcloud php occ config:app:set contentcredentials initial_scan_done --value false --type boolean
```

## API

- `GET  /ocs/v2.php/apps/contentcredentials/api/v1/files/{fileId}`: state, summary and full report (scans if needed)
- `POST /ocs/v2.php/apps/contentcredentials/api/v1/files/{fileId}/scan`: force a re-scan
- `POST /ocs/v2.php/apps/contentcredentials/api/v1/files/{fileId}/remote`: download the referenced remote manifest and validate it against the file

## Known limitations

- PDF support in c2pa-rs is new. Some PDFs with valid credentials can be reported as "none" ([c2pa-rs#2849](https://github.com/contentauth/c2pa-rs/issues/2849)).
- Thumbnails embedded in manifests are not shown.
- Only the x86_64 binary is built by default.

## Layout

```
appinfo/  lib/          PHP app (listener, scanner wrapper, remote manifests, initial scan job, OCS API, setup check)
src/                    Files integration (TypeScript, bundled with esbuild into js/)
scanner/                c2pa-scan, a small Rust CLI around the c2pa crate
build.sh                Docker-based build + packaging
bump-version.sh         sets the version in every file that records it (Makefile has shortcuts)
.github/workflows/      release.yml: builds and publishes a GitHub release for each v* tag
installer.sh            template for the single-file installer (payload appended by build.sh)
```

## License

MIT, © 2026 Leon Namowitz. See [LICENSE](LICENSE).

The built frontend bundle (`js/contentcredentials-init.mjs`) includes Nextcloud's JavaScript libraries (`@nextcloud/files` is AGPL-3.0-or-later; `@nextcloud/axios`, `router`, `l10n`, `auth`, `event-bus` and `initial-state` are GPL-3.0-or-later). The compiled bundle is therefore distributed under those licenses' terms; its license notices are in `js/contentcredentials-init.mjs.LEGAL.txt`. The scanner uses c2pa-rs (MIT/Apache-2.0).
