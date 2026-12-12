# Dukani POS — static marketing site (GitHub Pages)

This folder is a **static export** of the PHP storefront in `site/`, made for
GitHub Pages. GitHub Pages serves files only — it cannot run PHP or SQLite — so
this version has no checkout API and no review database. Instead:

- **Buy** opens a WhatsApp order summary; you reply with a secure M-Pesa/card
  payment link and issue the licence yourself.
- **Write a review** opens a WhatsApp message; you publish it in `site/` after
  checking it.
- **Legal pages** are static copies of the three documents.

Everything visual (hero, screenshots, pricing, FAQ, tour tabs, currency toggle)
matches the PHP site.

## Where it is published

Live at **https://slayknoxx.github.io/sajihardware-main/**.

GitHub Pages publishes the **`gh-pages`** branch of this repository (root
folder). That branch contains exactly the contents of this `docs/` folder, with
`index.html` at the top. `.nojekyll` stops GitHub from running Jekyll over it.
Nothing else in the project is published.

Only upload `docs/` — never the project root.

## Updating the live site

Edit, re-export, then publish:

```powershell
$env:PHP_INI_SCAN_DIR=""
php -c .\php-runtime.ini tools\export-static-site.php `
  --url=https://slayknoxx.github.io/sajihardware-main
powershell -File tools\publish-pages.ps1
```

`tools/publish-pages.ps1` copies `docs/` into a temporary repository and
force-pushes it to `gh-pages`. If the repository is renamed, the Pages URL
changes with it — re-export with the new `--url` so canonical/OG/sitemap stay
correct.

## Before you go live for real

These placeholders are in the exported pages and are refreshed from
`site/config.php` / `site/.env` when you re-export:

- WhatsApp number — currently `254700000000`
- email — `sales@dukanipos.co.ke`
- phone — `+254 700 000 000`
- canonical/OG URL — `https://slayknoxx.github.io/sajihardware-main/`

Set real values in `site/.env` (or pass them on the command line) and re-export
before pointing a real domain or advertising the page.

## What the exporter does

`tools/export-static-site.php` renders `site/index.php` and `site/legal.php`
with `DUKANI_STATIC_EXPORT` defined, rewrites `.php` links to `.html`, and
copies `site.css` plus the images. It does **not** touch
`docs/assets/site.js` — that file is the static-site script and is maintained
by hand.

## What this version cannot do

- Take payment or issue a licence key automatically.
- Store reviews or show new ones without a re-export.
- Sell/stream the installer download (`download.php`).

For those, host the real `site/` folder on PHP hosting (shared host or VPS) with
the domain pointed at it. GitHub is only the code repository there, not the web
server.
