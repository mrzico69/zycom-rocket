# ZYCOM Rocket

A free, lightweight WordPress speed, caching, image/database optimization, security scanner, and daily Telegram backup plugin. Built to run smoothly on any WordPress host — shared cPanel, CloudPanel, Apache, LiteSpeed, or Nginx VPS — without upsells or bloat.

[![WordPress](https://img.shields.io/badge/WordPress-6.0%2B-21759B?logo=wordpress&logoColor=white)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![WooCommerce Ready](https://img.shields.io/badge/WooCommerce-Compatible-96588A?logo=woocommerce&logoColor=white)](https://woocommerce.com/)
[![License: GPLv2+](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](LICENSE)

---

## Table of Contents

- [Download](#download)
- [Features & What Each Tool Does](#features--what-each-tool-does)
- [Installation (2 Minutes)](#installation-2-minutes)
- [Choosing a Speed Preset](#choosing-a-speed-preset)
- [Tab-by-Tab Usage Guide](#tab-by-tab-usage-guide)
- [Setting Up Daily Telegram Backups](#setting-up-daily-telegram-backups)
- [Optional Server Tips (Nginx / WebP / WP_CACHE)](#optional-server-tips-nginx--webp--wp_cache)
- [Troubleshooting & FAQ](#troubleshooting--faq)
- [Security & Privacy](#security--privacy)

---

## Download

- **Latest WordPress ZIP:** [Download `zycom-rocket.zip` (v1.0.2)](https://github.com/mrzico69/zycom-rocket/releases/latest/download/zycom-rocket.zip)
- **All Releases:** [GitHub Releases](https://github.com/mrzico69/zycom-rocket/releases)

> Always install the `zycom-rocket.zip` file from **Releases** so WordPress creates the `zycom-rocket/` plugin folder directly.

---

## Features & What Each Tool Does

### 1. Page Cache & Preloader
- **Static Disk Cache (`.html` + `.html.gz`):** Saves rendered pages on disk and serves them via `wp-content/advanced-cache.php` before WordPress boots. Automatically skips `.html.gz` if your server already runs `zlib.output_compression` so pages never get double-compressed.
- **Desktop & Mobile Cache Split:** Keeps separate cache files for phones and desktops when themes render different mobile layouts.
- **Ad-Traffic Friendly Cache Keys:** Strips tracking parameters (`fbclid`, `gclid`, `msclkid`, `yclid`, `mc_cid`, `mc_eid`, `utm_*`, `_ga`, `_gl`) so visitors clicking Facebook or Google Ads still get instant cached pages.
- **WooCommerce & Auth Safety:** Never serves cached HTML to logged-in users, password-protected posts, `/cart/`, `/checkout/`, `/my-account/`, active WooCommerce carts (`woocommerce_items_in_cart`), or responses emitting cart/auth `Set-Cookie` headers.
- **Auto-Purge & Batched Preloader:** Clears cache on post/product/stock/menu/theme updates, optionally purges your Nginx FastCGI cache folder and Redis object cache, and warms Desktop + Mobile pages in small time-guarded batches.

### 2. Frontend Speed & Core Web Vitals
- **Delay JavaScript Execution:** Holds third-party scripts (Facebook Pixel, Google Tag Manager, chat widgets, analytics) until the visitor scrolls, taps, moves the mouse, or presses a key (with an optional fallback timer). Keeps jQuery, WooCommerce checkout/cart scripts, payment gateways, and `<script type="text/template">` variation templates untouched.
- **Defer Non-Critical JS:** Defers frontend scripts safely while skipping scripts that carry inline `'after'` dependencies.
- **CSS & Google Fonts Optimization:** Minifies inline `<style>` blocks, adds `font-display=swap` to Google Fonts links, and supports optional async CSS loading.
- **LCP, CLS & Media Speed:**
  - Adds `fetchpriority="high"` and `decoding="async"` to the first hero image.
  - Adds missing `width` and `height` attributes on local images to prevent layout shift (CLS).
  - Lazy-loads below-the-fold images and `<iframe>` embeds.
  - **YouTube Facade:** Swaps heavy YouTube embeds for a lightweight thumbnail preview until clicked.
- **Dynamic Preconnect & Instant Hover Prefetch:** Detects external script/stylesheet origins automatically for `<link rel="preconnect">` hints, and uses Speculation Rules (with a hover prefetch fallback) so internal page clicks feel instant.
- **WordPress Bloat Control:** Removes emoji scripts, oEmbed discovery links, RSD/WLW/shortlink head tags, guest Dashicons CSS, throttles/disables Heartbeat, and disables `wc-cart-fragments` outside Cart and Checkout pages.

### 3. Daily Telegram Backup (Low Resource)
- **Streaming MySQL `.sql.gz` Dump:** Exports base database tables in 250-row batches directly into a gzip stream — uses under ~16 MB RAM and works without `exec()` or `mysqldump`.
- **Optional Themes + Plugins Archive:** Can bundle `wp-content/themes` and `plugins` alongside the SQL dump if total size stays under Telegram's 48 MB safe cap (automatically falls back to database-only with a caption note if larger).
- **Instant Confirmation & Cleanup:** Validates your Bot Token, sends a confirmation message right after saving, runs daily at your chosen hour, and deletes temporary backup files immediately after upload.

### 4. WebP & Image Optimizer
- Converts JPEG and PNG uploads to `.webp` using Imagick or GD, strips EXIF metadata, resizes oversized uploads (default `1920px`), and optionally stores originals with 1-click restore.

### 5. Database Cleaner
- Counts and cleans post revisions, auto-drafts, trashed posts, spam/trashed comments, expired transients, orphaned `postmeta`, expired WooCommerce sessions, and old Action Scheduler logs (manual or weekly automatic cleanup).

### 6. Site Health & Malware Scanner
- **Site Health:** Checks live page cache headers (`X-ZYCOM-Cache: HIT`), persistent object cache status, PHP/OPcache hit rate, WP-Cron health, `wp_options` autoload size + top 10 largest autoloaded rows, HTTPS, and `/uploads/` PHP execution blocking.
- **Malware & Integrity Scanner:** Verifies WordPress core files against official `api.wordpress.org` checksums, flags unexpected PHP files inside `/wp-admin/`, `/wp-includes/`, `/uploads/`, and `/cache/`, scans plugins/themes for obfuscated `eval`/shell execution patterns, and lets you inspect code snippets, whitelist, or quarantine/restore files.

---

## Installation (2 Minutes)

1. Make sure your server runs **WordPress 6.0+** and **PHP 7.4+** (PHP 8.0+ recommended).
2. Download **[`zycom-rocket.zip`](https://github.com/mrzico69/zycom-rocket/releases/latest/download/zycom-rocket.zip)**.
3. In your WordPress dashboard, go to **Plugins -> Add New -> Upload Plugin**.
4. Select `zycom-rocket.zip`, click **Install Now**, and click **Activate Plugin**.
5. Open **ZYCOM Rocket** from the left sidebar (and find quick Purge/Backup links in the top Admin Bar).

> **Note:** On activation, ZYCOM Rocket creates `wp-content/advanced-cache.php` and attempts to add `define( 'WP_CACHE', true );` to `wp-config.php`. If your `wp-config.php` is read-only, add that line manually right after `<?php`.

---

## Choosing a Speed Preset

Open **ZYCOM Rocket -> Overview** and pick one of the three presets:

- **Safe:** Turns on static gzip Page Cache, HTML/CSS minification, Lazy Load, Hero `fetchpriority`, Image Dimensions, Dynamic Preconnect, and YouTube Facade. Good for complex page builders or custom checkouts.
- **Recommended** *(Default)*: Everything in **Safe**, plus safe JS Defer, Instant Hover Prefetch, and disabling WooCommerce Cart Fragments outside Cart/Checkout. Best starting point for most stores and blogs.
- **Maximum Speed:** Everything in **Recommended**, plus **Delay JavaScript** (waits for user scroll/tap) and **Async CSS**. Run a quick check on your Cart, Checkout, and mobile menu after turning this on.

---

## Tab-by-Tab Usage Guide

### 1. Overview
- Check how many cached pages are on disk, images optimized, cleanable DB rows, and Telegram backup status.
- Apply a speed preset, click **Purge Disk + Object Cache**, or click **Preload Pages Now** to warm your homepage, shop, categories, posts, and products for both desktop and mobile visitors.

### 2. Cache & Speed
- Fine-tune Page Cache TTL (default `12` hours), Mobile Cache split, Preload batch size, and **Never Cache URLs** (e.g., `/cart/`, `/checkout/`, `/my-account/`).
- Adjust **Delay JS Safe Exclusions** or **Defer JS Exclusions** if a specific theme or payment plugin script needs to run immediately on page load.

### 3. Telegram Backup
See [Setting Up Daily Telegram Backups](#setting-up-daily-telegram-backups) below.

### 4. Images & DB
- Click **Optimize Remaining** to convert existing JPEG/PNG images to WebP in small batches without timing out.
- Use **Restore Originals** to revert images anytime, or **Delete Backups** once you're happy with the results to free disk space.
- Under **Database Cleanup**, click **Clean** next to any row or **Clean All Items**, and optionally turn on **Weekly** automatic cleanup.

### 5. Health & Security
- Click **Run Health Checks** to verify cache hits, OPcache, overdue cron jobs, autoload bloat, and uploads security.
- Click **Run Full Scan** to audit WordPress core checksums and plugin/theme PHP files. Click **Code** to preview any flagged line, **Ignore** to whitelist safe files, or **Quarantine** to isolate suspicious files safely.

### 6. Tools & Sync
- **Nginx FastCGI Cache Path (Optional):** If you run your own Nginx VPS with FastCGI cache (for example `/var/cache/nginx/mysite`), enter the folder path so ZYCOM Rocket purges Nginx alongside its own disk cache. Leave blank on shared/cPanel/LiteSpeed hosting.
- **Export / Import JSON:** Copy settings cleanly across multiple WordPress sites (your Telegram Bot Token is excluded from exports for security).
- **Delete Settings & Logs on Uninstall:** Enable this if you want deleting the plugin to wipe all saved ZYCOM Rocket options and drop-ins.

---

## Setting Up Daily Telegram Backups

1. Open **@BotFather** in Telegram, send `/newbot`, give it a name, and copy the **Bot Token** (`123456789:AAH...`).
2. Open **@userinfobot** in Telegram to get your numeric **Chat ID** (or your group/channel ID starting with `-100...`).
3. **Important:** Open your new bot in Telegram and tap **Start** (Telegram blocks bots from messaging you until you press Start once).
4. In WordPress, go to **ZYCOM Rocket -> Telegram Backup**.
5. Turn on **Enable Daily Automatic Telegram Backup**, paste your **Bot Token** and **Chat ID**, pick your daily hour and scope (**Database Only** is recommended for lowest RAM), and click **Save & Send Confirmation**.
6. You will receive a confirmation message inside Telegram immediately. Click **Send Backup Now** anytime to test an immediate upload.

---

## Optional Server Tips (Nginx / WebP / WP_CACHE)

- **Verify Page Cache Is Working:** Open your homepage in an Incognito/Private browser tab (logged out), open DevTools -> **Network**, and reload twice. The response headers should show:
  ```text
  X-ZYCOM-Cache: HIT
  ```
- **Serving `.webp` Siblings on Nginx (Optional):** ZYCOM Rocket saves WebP copies right beside originals as `image.jpg.webp`. On Nginx, you can serve them automatically to supported browsers with:
  ```nginx
  map $http_accept $webp_ext {
      default "";
      "~*webp" ".webp";
  }

  location ~* ^/wp-content/.*\.(jpe?g|png)$ {
      add_header Vary "Accept";
      try_files $uri$webp_ext $uri =404;
  }
  ```

---

## Troubleshooting & FAQ

- **I see `X-ZYCOM-Cache: MISS` instead of `HIT`:**
  Make sure you are logged out (or testing in an Incognito window), your cart is empty, and `WP_CACHE` is `true` in `wp-config.php`. The first visit generates the cache (`MISS`), and the second visit serves from disk (`HIT`).
- **A payment gateway or product variation script broke under "Maximum Speed":**
  Switch to the **Recommended** preset, or add the script's filename/handle to **Delay JS Safe Exclusions** under **Cache & Speed**.
- **Telegram says `chat not found` or `Forbidden`:**
  Make sure you opened your bot in Telegram and tapped **Start** at least once, and double-check your numeric Chat ID.
- **Will it conflict with Redis Object Cache?**
  No. Redis caches database/object queries in memory while ZYCOM Rocket caches full HTML pages and frontend assets. They complement each other, and **Purge Disk + Object Cache** clears both together.

---

## Security & Privacy

- **Encrypted Secrets:** Your Telegram Bot Token is encrypted in `wp_options` using `AES-256-GCM` keyed from your WordPress salts (`ZYCOM_Rocket_Crypto`).
- **Zero Backup Leftovers:** Temporary `.sql.gz` / `.zip` backup archives are written inside a `.htaccess`-protected folder and deleted immediately after Telegram confirms receipt.
- **No Harmful Code & Minimal Usage Check:** Contains no backdoors, obfuscation, or customer tracking. Sends only a lightweight activation/deactivation/daily heartbeat check (`site_url`, `site_name`, `plugin_slug`, `plugin_version`, WP/WC/PHP versions, and `active`/`inactive` status) for install counting — zero customer, order, backup, or token data is ever sent.

---

## Author

Built by **Zico (ZYCOM)** — [@mrzico69](https://github.com/mrzico69)

Licensed under **GPLv2 or later**. See [LICENSE](LICENSE) for details.
