# ZYCOM Rocket

Free, universal WordPress speed, caching, image/database optimization, security scanner, and daily Telegram backup plugin. Works on any host — shared cPanel, CloudPanel, Apache, LiteSpeed, or Nginx VPS.

[![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759B?logo=wordpress&logoColor=white)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License: GPLv2+](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](LICENSE)

---

## Download

- **Ready-to-Upload WordPress ZIP:** [Download `zycom-rocket.zip` (v1.0.1)](https://github.com/mrzico69/zycom-rocket/releases/latest/download/zycom-rocket.zip)
- **All Releases:** [Releases Page](https://github.com/mrzico69/zycom-rocket/releases)

---

## What It Includes

| Tool | What It Does |
|---|---|
| **Static Page Cache (`.html` + `.html.gz`)** | Writes pre-compressed pages and serves them via `advanced-cache.php` before WordPress boots. Strips ad tracking params (`fbclid`, `gclid`, `utm_*`) so paid traffic still hits warm cache, while bypassing Cart, Checkout, My Account, and logged-in users. |
| **Desktop & Mobile Cache Split + Preloader** | Separates mobile and desktop cache buckets and warms pages in small batches after a purge or every 6 hours. |
| **Delay & Defer JavaScript** | Delays third-party pixels, analytics, and non-essential scripts until the visitor's first scroll, tap, or keypress (with safe exclusions for jQuery, WooCommerce checkout, and payment gateways). |
| **CSS & Font Speed** | Minifies inline CSS, optionally loads stylesheets asynchronously, and enforces `font-display=swap` on Google Fonts. |
| **Media & Core Web Vitals** | Marks the hero image `fetchpriority="high"`, adds missing `width`/`height` attributes, lazy-loads below-the-fold images, replaces heavy YouTube iframes with a click-to-play preview, and adds instant link hover prefetching. |
| **Daily Telegram Backup** | Streams a compressed MySQL `.sql.gz` database dump (under ~16 MB RAM) directly to your Telegram bot every day and deletes the local temp file right after sending. Optional mode includes Themes & Plugins under Telegram's 48 MB limit. |
| **WebP & Image Optimizer** | Converts JPEG/PNG uploads to WebP via Imagick/GD, resizes oversized uploads, and keeps optional original backups with 1-click restore. |
| **Database Cleanup** | Clears revisions, auto-drafts, trashed posts, spam comments, expired transients, orphaned post meta, expired WooCommerce sessions, and old Action Scheduler logs. |
| **Site Health & Malware Scanner** | Tests live cache headers, OPcache, WP-Cron, autoloaded options size, and scans WordPress core checksums, uploads executables, and suspicious PHP patterns with quarantine/restore. |

---

## Install in 2 Minutes

1. Download **[`zycom-rocket.zip`](https://github.com/mrzico69/zycom-rocket/releases/latest/download/zycom-rocket.zip)**.
2. In WordPress Admin, go to **Plugins -> Add New -> Upload Plugin**.
3. Choose `zycom-rocket.zip`, click **Install Now**, and click **Activate Plugin**.
4. Open **ZYCOM Rocket** from your WordPress sidebar and pick a preset:
   - **Recommended** works cleanly on almost every theme and WooCommerce store.
   - **Maximum Speed** turns on Delay JS and Async CSS (place a quick test order after enabling).

---

## Setting Up Daily Telegram Backup

1. Open **@BotFather** on Telegram, send `/newbot`, and copy your **Bot Token**.
2. Open **@userinfobot** to get your **Chat ID**, then open your new bot and tap **Start**.
3. In WordPress, go to **ZYCOM Rocket -> Telegram Backup**.
4. Turn on **Enable Daily Automatic Telegram Backup**, paste your **Bot Token** and **Chat ID**, choose your daily hour and scope (**Database Only** recommended for shared hosting), and click **Save & Send Confirmation**.
5. You will receive an instant confirmation message in Telegram. Click **Send Backup Now** anytime to test a live backup.

---

## Security & Privacy

- Your Telegram Bot Token is encrypted in WordPress options using `AES-256-GCM` keyed from your site's WordPress salts.
- Temporary backup files are deleted immediately after upload.
- Sends a lightweight daily check (`site_url`, `site_name`, `plugin_slug`, `plugin_version`, WP/WC/PHP versions, and active/inactive status) for plugin usage counting — zero customer, order, backup, or token data is ever sent.

---

## Author

Built by **Zico (ZYCOM)** — [@mrzico69](https://github.com/mrzico69)

Licensed under **GPLv2 or later**. See [LICENSE](LICENSE).
