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

## Publish it

Upload **the contents of this `docs/` folder** — not the whole project:

```
docs/
  .nojekyll
  index.html
  legal-terms.html
  legal-refunds.html
  legal-privacy.html
  robots.txt
  sitemap.xml
  assets/site.css
  assets/site.js
  assets/img/...
```

1. Create a repository (for example `dukani-pos-site`) or use this repo.
2. Copy the contents of `docs/` to the repo root, **or** leave them in `docs/`
   if you publish from this repository.
3. In GitHub: **Settings → Pages → Build and deployment**
   - Source: **Deploy from a branch**
   - Branch: `main`, folder: `/ (root)` or `/docs`
4. Open `https://<username>.github.io/<repository>/`.

`.nojekyll` must be uploaded (it stops GitHub's Jekyll step from touching the
files). The file starts with a dot, so make sure your upload tool shows hidden
files.

## Before you publish

These placeholders are in the exported pages and are refreshed from
`site/config.php` / `site/.env` when you re-export:

- WhatsApp number — currently `254700000000`
- email — `sales@dukanipos.co.ke`
- phone — `+254 700 000 000`
- canonical/OG URL — `https://dukanipos.co.ke`

Set real values in `site/.env` (or pass them on the command line) and re-export.

## Regenerate after changing the design

From the project root:

```powershell
$env:PHP_INI_SCAN_DIR=""
php -c .\php-runtime.ini tools\export-static-site.php `
  --whatsapp=254712345678 `
  --email=sales@dukanipos.co.ke `
  --phone="+254 712 345 678" `
  --url=https://dukanipos.co.ke
```

The exporter renders `site/index.php` and `site/legal.php` with
`DUKANI_STATIC_EXPORT` defined, rewrites `.php` links to `.html`, and copies
`site.css` plus the images. It does **not** touch `docs/assets/site.js` — that
file is the static-site script and is maintained by hand.

## What this version cannot do

- Take payment or issue a licence key automatically.
- Store reviews or show new ones without a re-export.
- Sell/stream the installer download (`download.php`).

For those, host the real `site/` folder on PHP hosting (shared host or VPS) with
the domain pointed at it. GitHub is only the code repository there, not the web
server.
