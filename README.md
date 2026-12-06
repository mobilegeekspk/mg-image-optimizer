# Mobile Geeks Image Optimizer

Free WordPress plugin that compresses images **on your own server**, makes WebP and AVIF copies, and serves them with `<picture>` tags. No API key, no account, no monthly quota, no outside service.

Until version 1.2.5 it was called MG Image Optimizer. It is the plugin we use on our own shop, [mobilegeeks.pk](https://www.mobilegeeks.pk/), a mobile accessories store in Lahore with over 1,000 pages.

- **Plugin page and download:** https://www.mobilegeeks.pk/image-optimizer/
- **Free image check tool** (will PageSpeed flag this image?): https://www.mobilegeeks.pk/lighthouse-image-check/
- **Licence:** GPLv2 or later

## What makes it different

**1. It aims to pass Lighthouse "Improve image delivery", not just "convert to WebP".**
Lighthouse flags an image when it uses more than 2/12 of a byte per pixel (about 0.167), and that includes WebP and AVIF files. A heavy WebP is still flagged, this time with "increase the compression". The plugin checks every WebP and AVIF copy against a bytes-per-pixel budget (0.14 by default, a little under Lighthouse's line). If a copy is over the budget, it lowers the quality step by step, never below a safe floor, until the copy fits.

**2. It can learn how wide your images really are (optional, off by default).**
Themes often write a `sizes=""` hint that is much bigger than the box the image fills, so phones download files that are too large. When you turn this on, a small script on a share of visits (30% by default) measures how wide each image is shown, and the plugin writes that width into `sizes=""`. The report goes to your own site only. See [Privacy](#privacy).

## Features

- JPEG and PNG compression, plus WebP and AVIF copies of the original and every thumbnail size (Imagick or GD).
- `<picture>` delivery that is safe with page caches and CDNs such as Cloudflare. `display:contents` keeps your layout unchanged.
- Adds `srcset` and `sizes` to page-builder images that have none.
- Switches CSS background images in inline styles to WebP, and points image preloads to the format the page actually uses.
- WooCommerce gallery and variation images switch to WebP in place.
- New uploads are optimized in the background. Bulk optimization with progress, stop and resume.
- Backups with one-click restore.
- Works alongside Imagify: re-uses existing `photo.jpg.webp` files and never compresses an already compressed file twice.
- Clears only the affected pages in WP Rocket, LiteSpeed Cache and other supported caches.
- WP-CLI: `wp mgio status | optimize | restore | info | bulk | selftest`.
- WordPress Abilities API: `mgio/get-status`, `mgio/optimize-media`, `mgio/restore-media`, `mgio/bulk-optimize` and more.

Add `?mgio=off` to any page address to see it without WebP/AVIF delivery.

## Install

1. Download the ZIP from the [plugin page](https://www.mobilegeeks.pk/image-optimizer/) or from [Releases](../../releases).
2. In WordPress: Plugins → Add New → Upload Plugin → choose the ZIP → Activate.
3. Media → Mobile Geeks Image Optimizer → Tools → **Run self-test**.
4. Dashboard → **Optimize all remaining images**.

Requires WordPress 6.5+ and PHP 8.0+.

Updating from MG Image Optimizer 1.2.5 or older: the folder name changed, so WordPress installs it as a new plugin. Deactivate the old one, then activate the new one. Your settings are shared. Remove the old folder by FTP or file manager: the Delete button in WordPress runs the uninstaller, which removes the settings and image records.

## Tested

- [Plugin Check](https://wordpress.org/plugins/plugin-check/) (all categories): **0 errors**. The remaining warnings and the reason for each are listed in [TEST-RESULTS.md](TEST-RESULTS.md).
- In WordPress Playground (WordPress 7.1.5, PHP 8.3), a 1200 × 800 JPEG upload went from 738,016 to 229,610 bytes, all four thumbnail sizes got WebP copies, and Restore brought the original back byte for byte.
- Not tested yet: AVIF output (Playground's PHP has no AVIF encoder) and a PHP 8.0 run.

## Privacy

The plugin makes no requests to outside services and sends nothing to us.

"Learn real image widths" is off by default. When you turn it on in the Settings tab, about 30% of page views measure how wide each image is shown. Each sends one short report to your own site (`/wp-json/mgio/v1/sizes`): the page path with a signature, the page type, whether the screen is narrower than 768 px, the screen width, and the width of each image. No cookies, no IP storage, no user IDs. Turn it off in Settings, or change the share with the `mgio_sizes_sample_rate` filter.

## Support

Open an [issue](../../issues), or contact us through https://www.mobilegeeks.pk/contact-us/.

## Changelog

See [readme.txt](readme.txt). Highlights:
- **1.2.6:** new name; width measuring is off by default and its reports are signed by the site; per-image permission check in the Abilities API.
- **1.2.5:** files written with the WordPress filesystem API; Plugin Check errors 37 → 0.
- **1.2.4 / 1.2.3:** background work no longer wipes the whole WP Rocket and Cloudflare cache.
- **1.2.2:** the width-measuring script no longer forces a layout. It uses IntersectionObserver.
