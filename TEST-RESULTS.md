# MG Image Optimizer 1.2.5: test results (6 Dec 2026)

Version 1.2.5 is the public release of 1.2.4, the version that runs on mobilegeeks.pk, with the Plugin Check fixes below.
Release ZIP: `mg-image-optimizer-1.2.5.zip` (sha256 b0a3c06f139cb5876a3438d97b452e0a8afcaa978e4d0fcebb11f074e5760a3e).

## Plugin Check (official plugin, WordPress Playground, WordPress 7.1.5, PHP 8.3)

All categories: General, Plugin Repo, Security, Performance, Accessibility.

| Version | Errors | Warnings |
|---|---|---|
| 1.2.4 (live code) | 37 | 33 |
| 1.2.5 (this copy) | **0** | 31 |

Errors fixed in 1.2.5:
- 9 × `unlink()` → `wp_delete_file()`; 1 × `rmdir()` → WP_Filesystem.
- Temp file written with WP_Filesystem `put_contents()` and WordPress file permissions (was `file_put_contents` + `chmod`).
- The final swap into place stays `rename()` (one ignored line, with a comment): `WP_Filesystem::move()` deletes the old file first, so a visitor or CDN could get a missing image for a moment.
- 17 × `mt_rand`/`mt_srand` in the self-test pictures → the plugin's own repeatable generator.
- 8 × exception messages escaped with `esc_html()`.

Warnings also fixed: the page address stored with found images is sanitized (`esc_url_raw`); the uninstall loop variable is prefixed.

Warnings left (31), and why:
- Direct database queries (Stats, Queue, Cli, Rewriter, uninstall): counting and listing attachments by meta status. WordPress has no API for these counts; results are cached in the `mgio_stats` transient. The uninstall queries remove the plugin's own rows.
- `set_time_limit` in Found and Attachment: image encoding can take longer than the default limit.
- "Non-prefixed hook": `https_local_ssl_verify` (WordPress core filter), `litespeed_purge_all` / `litespeed_purge_url` (LiteSpeed Cache's hooks). Not ours to rename.
- "post__not_in / exclude" in Settings: a false positive, `exclude` is a setting name.
- Interpolated placeholders in Rewriter: the IN () list is built from `%s` placeholders and passed to `prepare()`.

## Functional test (Playground)

- Activates without errors; header reads 1.2.5.
- Self-test: 960×640 JPEG 328.5 KB → WebP 84.5 KB (−74%). AVIF not available on Playground's PHP build. The "Content-Type: text/plain" note is Playground's own web server.
- Real upload, 1200×800 JPEG: original 738,016 → 229,610 bytes, all 4 thumbnail sizes compressed with WebP copies, no `.mgio-tmp` files left, restore brought the original back (738,016 bytes).

## Not checked yet

- PHP 8.0 parse check: the local PHP 8.0 runtime hung, so it was not run. The 1.2.5 changes use no syntax newer than PHP 7.4.
- AVIF output (needs a server with AVIF in Imagick or GD).
- Picture-tag delivery on a real theme, and the learned-widths script, were not re-tested: their code did not change.
